<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\RecordCodCollectionRequest;
use App\Http\Requests\Tenant\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\UserTenant;
use App\Services\InventoryService;
use App\Services\Orders\CodCollectionService;
use App\Services\Orders\OrderLifecycleService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantAdminOrderController extends Controller
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
        private readonly InventoryService $inventory,
        private readonly CodCollectionService $cod,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Order::with(['items', 'customer'])->withExists('bankHubPayment as uses_bank_hub');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'ilike', "%{$search}%")
                    ->orWhere('customer_name', 'ilike', "%{$search}%")
                    ->orWhere('customer_phone', 'ilike', "%{$search}%")
                    ->orWhere('customer_email', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('financial_status')) {
            $query->where('financial_status', $request->input('financial_status'));
        }

        if ($request->filled('fulfillment_status')) {
            $query->where('fulfillment_status', $request->input('fulfillment_status'));
        }

        // Status counts are store-wide totals, not filtered by the query above.
        // They must not be folded into the order collection.
        $statusCounts = [
            'all' => Order::count(),
            'open' => Order::where('status', 'open')->count(),
            'confirmed' => Order::where('status', 'confirmed')->count(),
            'completed' => Order::where('status', 'completed')->count(),
            'cancelled' => Order::where('status', 'cancelled')->count(),
        ];

        $orders = $query->latest('created_at')->paginate($request->input('per_page', 15));

        return ApiResponse::paginated(
            $orders->through(fn (Order $order) => OrderResource::make($order)->resolve()),
            ['status_counts' => $statusCounts],
        );
    }

    public function show(int $id): JsonResponse
    {
        $order = Order::with(['items.variant.product.thumbnail.media', 'customer', 'returns', 'paymentEvents'])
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
            $order = DB::transaction(function () use ($id, $validated) {
                $order = Order::with('items')->lockForUpdate()->findOrFail($id);

                if (isset($validated['financial_status']) && $validated['financial_status'] !== $order->financial_status) {
                    // Bank-hub money is confirmed only by a verified IPN.
                    if ($order->payment_method === 'banking' && $order->bankHubPayment()->exists()) {
                        abort(422, 'Trạng thái thanh toán VietQR sandbox được xác nhận từ SePay.');
                    }

                    if ($validated['financial_status'] === 'paid') {
                        throw new CheckoutException(
                            'payment_requires_evidence',
                            'Ghi nhận đã thanh toán cần bằng chứng thu tiền (COD collection hoặc IPN).',
                        );
                    }
                }

                // Validate every axis against the same pre-state, then check the
                // combined result is legal (blocks cancelled+fulfilled in one PUT).
                $this->lifecycle->assertTransitionSet($order, $validated);

                $previousStatus = $order->status;
                $previousFulfillment = $order->fulfillment_status;

                $this->lifecycle->apply($order, $validated);

                // Stock effects follow the transition, using the same inventory
                // truth as checkout, and only for the branch that just happened.
                if (($validated['status'] ?? null) === 'cancelled' && $previousStatus !== 'cancelled') {
                    // Only orders that never had reservations may use the legacy
                    // restore; a dispatched order already consumed physical stock.
                    if (! $this->inventory->hasReservationHistory($order)) {
                        $this->inventory->restoreLegacyStock($order);
                    } else {
                        $this->inventory->releaseForOrder($order);
                    }
                }

                if (($validated['fulfillment_status'] ?? null) === 'fulfilled'
                    && $previousFulfillment === 'unfulfilled') {
                    $this->inventory->dispatchForOrder($order);
                }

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
            OrderResource::make($order->fresh(['items', 'customer'])),
            'Cập nhật trạng thái đơn hàng thành công.',
        );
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

    /**
     * COD: the shop received the courier's remittance. This is what marks paid.
     */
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
