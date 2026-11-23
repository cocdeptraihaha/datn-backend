<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantAdminOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Order::with(['items', 'customer']);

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

        // Status counts for quick tabs
        $statusCounts = [
            'all' => Order::count(),
            'open' => Order::where('status', 'open')->count(),
            'confirmed' => Order::where('status', 'confirmed')->count(),
            'completed' => Order::where('status', 'completed')->count(),
            'cancelled' => Order::where('status', 'cancelled')->count(),
        ];

        $orders = $query->latest('created_at')->paginate($request->input('per_page', 15));

        return response()->json([
            'orders' => $orders,
            'status_counts' => $statusCounts,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $order = Order::with(['items.variant.product.thumbnail.media', 'customer', 'returns'])->findOrFail($id);

        return response()->json([
            'order' => $order,
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:open,confirmed,completed,cancelled',
            'financial_status' => 'sometimes|string|in:pending,paid,refunded',
            'fulfillment_status' => 'sometimes|string|in:unfulfilled,fulfilled,delivered',
        ]);

        $order = Order::with('items')->findOrFail($id);
        $previousStatus = $order->status;

        DB::transaction(function () use ($order, $validated, $previousStatus) {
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
        });

        return response()->json([
            'message' => 'Cập nhật trạng thái đơn hàng thành công.',
            'order' => $order->fresh(['items', 'customer']),
        ]);
    }
}
