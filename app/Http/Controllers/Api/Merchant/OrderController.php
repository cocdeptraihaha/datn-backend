<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\RecordCodCollectionRequest;
use App\Http\Requests\Tenant\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Fulfillment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\UserTenant;
use App\Services\Inventory\InventoryService;
use App\Services\Orders\CodCollectionService;
use App\Services\Orders\MerchantOrderCancellationService;
use App\Services\Orders\OrderLifecycleService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
        private readonly InventoryService $inventory,
        private readonly CodCollectionService $cod,
        private readonly MerchantOrderCancellationService $cancellation,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Order::with(['items' => fn ($query) => $query->orderBy('id'), 'customer', 'refunds:id,order_id,status'])->withExists('bankHubPayment as uses_bank_hub');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereLike('order_number', "%{$search}%")
                    ->orWhereLike('customer_name', "%{$search}%")
                    ->orWhereLike('customer_phone', "%{$search}%")
                    ->orWhereLike('customer_email', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            if ($request->input('status') === 'open') {
                $query->awaitingConfirmation();
            } else {
                $query->where('status', $request->input('status'));
            }
        }

        if ($request->filled('financial_status')) {
            $query->where('financial_status', $request->input('financial_status'));
        }

        if ($request->filled('fulfillment_status')) {
            $query->where('fulfillment_status', $request->input('fulfillment_status'));
        }

        $request->validate(['cod_pending_remittance' => ['sometimes', 'boolean']]);

        if ($request->boolean('cod_pending_remittance')) {
            $query->pendingCodRemittance();
        }

        $statusCounts = [
            'all' => Order::count(),
            'open' => Order::query()->awaitingConfirmation()->count(),
            'confirmed' => Order::where('status', 'confirmed')->count(),
            'completed' => Order::where('status', 'completed')->count(),
            'cancelled' => Order::where('status', 'cancelled')->count(),
        ];

        $orders = $query->latest('created_at')->paginate($request->input('per_page', 15));

        // Preserve the existing list's item snapshots for consumers, but fetch
        // catalog images only for the first line of each order, in one batch.
        $firstItems = $orders->getCollection()->map(fn (Order $order) => $order->items->first())->filter()->values()->all();
        (new OrderItem)->newCollection($firstItems)->load(OrderItem::imageRelations());

        return ApiResponse::paginated(
            $orders->through(fn (Order $order) => OrderResource::make($order)->withRefundLinks()->withItemPreview()->resolve()),
            ['status_counts' => $statusCounts],
        );
    }

    public function show(int $id): JsonResponse
    {
        $order = Order::with(['items' => fn ($query) => $query->orderBy('id')->with(OrderItem::imageRelations()), 'customer', 'returns', 'refunds.order:id,order_number', 'paymentEvents'])
            ->withExists('bankHubPayment as uses_bank_hub')->findOrFail($id);

        // Only the merchant-admin detail exposes COD evidence and allowed actions.
        return ApiResponse::item(OrderResource::make($order)->withAdminDetail());
    }

    public function updateStatus(UpdateOrderStatusRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        // The route only guards `orders.update_status`, but each axis has its own
        // permission in the P0 matrix. Enforce it per changed axis here so a
        // caller with only `orders.update_status` cannot silently move shipping
        // (which reserved `fulfillments.update_status`).
        $required = ['orders.update_status'];

        if (array_key_exists('fulfillment_status', $validated)) {
            $required[] = 'fulfillments.update_status';
        }

        if (($denied = $this->missingPermissions($required)) !== null) {
            return response()->json([
                'message' => 'Forbidden: Insufficient permissions.',
                'required_permissions' => $denied,
            ], 403);
        }

        try {
            if (($validated['status'] ?? null) === 'cancelled') {
                $order = $this->cancellation->cancel($id, (int) $request->user()->id, $validated);

                $hasOutstandingCancellationRefund = OrderRefund::query()
                    ->where('cancellation_order_id', $order->id)
                    ->whereIn('status', [OrderRefund::PENDING, OrderRefund::APPROVED])
                    ->exists();

                return ApiResponse::entity(
                    OrderResource::make($order->fresh(['items', 'customer']))->withAllowedActions(),
                    $hasOutstandingCancellationRefund
                        ? 'Đã hủy đơn; nghĩa vụ hoàn tiền chưa hoàn tất (chưa chuyển tiền tự động).'
                        : 'Đã hủy đơn.',
                );
            }

            $order = DB::transaction(function () use ($id, $validated) {
                $order = Order::with('items')->lockForUpdate()->findOrFail($id);

                if (isset($validated['financial_status']) && $validated['financial_status'] !== $order->financial_status) {
                    // Financial state is derived from recorded settlements and refund
                    // confirmations, never by the generic order-status endpoint.
                    if (in_array($validated['financial_status'], ['partially_refunded', 'refunded'], true)) {
                        throw new CheckoutException(
                            'refund_requires_evidence',
                            'Chỉ xác nhận phiếu hoàn tiền mới được cập nhật trạng thái hoàn tiền.',
                            [],
                            422,
                        );
                    }

                    throw new CheckoutException(
                        'payment_requires_evidence',
                        'Trạng thái thanh toán chỉ thay đổi khi có bằng chứng thu tiền hoặc hoàn tiền.',
                        [],
                        422,
                    );
                }

                $this->lifecycle->assertTransitionSet($order, $validated);

                $previousFulfillment = $order->fulfillment_status;

                $this->lifecycle->apply($order, $validated);

                if (($validated['fulfillment_status'] ?? null) === 'fulfilled'
                    && $previousFulfillment === 'unfulfilled') {
                    $this->inventory->dispatchForOrder($order);
                }

                $this->syncFulfillmentRecord($order, $previousFulfillment);

                DashboardCache::forgetAfterCommit();

                return $order;
            });
        } catch (CheckoutException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status);
        }

        return ApiResponse::entity(
            OrderResource::make($order->fresh(['items', 'customer']))->withAllowedActions(),
            'Cập nhật trạng thái đơn hàng thành công.',
        );
    }

    private function syncFulfillmentRecord(Order $order, ?string $previousFulfillment): void
    {
        if ($order->fulfillment_status === 'fulfilled' && $previousFulfillment === 'unfulfilled') {
            $fulfillment = Fulfillment::query()
                ->where('order_id', $order->id)
                ->orderByDesc('id')
                ->first();

            if ($fulfillment === null) {
                Fulfillment::create([
                    'order_id' => $order->id,
                    'status' => 'shipped',
                ]);
            } elseif ($fulfillment->status === 'pending') {
                $fulfillment->update(['status' => 'shipped']);
            }

            return;
        }

        if ($order->fulfillment_status === 'delivered' && $previousFulfillment === 'fulfilled') {
            Fulfillment::query()
                ->where('order_id', $order->id)
                ->orderByDesc('id')
                ->first()
                ?->update(['status' => 'delivered']);
        }
    }

    /**
     * COD: the customer paid the courier. Records evidence; never marks paid.
     */
    public function recordCodCollection(RecordCodCollectionRequest $request, int $id): JsonResponse
    {
        return $this->codResponse(fn (Order $order): Order => $this->cod->recordCustomerCollected(
            $order,
            (int) $request->user()->id,
            $request->validated('amount_dong'),
            $request->validated('reference'),
            $request->validated('note'),
        ), $id, 'Đã ghi nhận khách trả tiền cho đơn COD.');
    }

    public function recordCodRemittance(RecordCodCollectionRequest $request, int $id): JsonResponse
    {
        return $this->codResponse(fn (Order $order): Order => $this->cod->recordMerchantRemitted(
            $order,
            (int) $request->user()->id,
            $request->validated('amount_dong'),
            $request->validated('reference'),
            $request->validated('note'),
        ), $id, 'Đã ghi nhận shop nhận tiền COD.');
    }

    /**
     * Permissions the current membership lacks, or null when all are granted.
     *
     * Mirrors CheckTenantPermission: a wildcard grant satisfies everything.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>|null
     */
    private function missingPermissions(array $permissions): ?array
    {
        $membership = request()->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            return $permissions;
        }

        $granted = $membership->effectivePermissions();

        if (in_array('*', $granted, true)) {
            return null;
        }

        $missing = array_values(array_diff($permissions, $granted));

        return $missing === [] ? null : $missing;
    }

    private function codResponse(callable $mutate, int $id, string $message): JsonResponse
    {
        $order = Order::query()->findOrFail($id);

        try {
            $order = $mutate($order);
        } catch (CheckoutException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status);
        }

        DashboardCache::forget();

        return ApiResponse::entity(OrderResource::make($order->load('items')), $message);
    }
}
