<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantAdminOrderController extends Controller
{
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
        $order = Order::with(['items.variant.product.thumbnail.media', 'customer', 'returns'])
            ->withExists('bankHubPayment as uses_bank_hub')->findOrFail($id);

        return ApiResponse::item(OrderResource::make($order));
    }

    public function updateStatus(UpdateOrderStatusRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $order = DB::transaction(function () use ($id, $validated) {
            $order = Order::with('items')->lockForUpdate()->findOrFail($id);
            $previousStatus = $order->status;
            if (isset($validated['financial_status']) && $validated['financial_status'] !== $order->financial_status
                && $order->payment_method === 'banking' && $order->bankHubPayment()->exists()) {
                // Giữ nguyên 422 (cần $order đã lock nên không thể đưa lên FormRequest).
                abort(422, 'Trạng thái thanh toán VietQR sandbox được xác nhận từ SePay.');
            }
            $order->fill($validated);
            $order->save();

            // If order transitioned to cancelled, restore variant stock
            if (isset($validated['status']) && $validated['status'] === 'cancelled' && $previousStatus !== 'cancelled') {
                foreach ($order->items as $item) {
                    if ($item->variant_id) {
                        ProductVariant::where('id', $item->variant_id)->increment('stock_quantity', $item->quantity);
                    }
                }
            }

            return $order;
        });

        return ApiResponse::entity(
            OrderResource::make($order->fresh(['items', 'customer'])),
            'Cập nhật trạng thái đơn hàng thành công.',
        );
    }
}
