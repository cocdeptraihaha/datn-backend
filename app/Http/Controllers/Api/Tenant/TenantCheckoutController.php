<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantCheckoutController extends Controller
{
    public function placeOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:32',
            'customer_email' => 'nullable|email|max:255',
            'shipping_address' => 'required|array',
            'shipping_address.address' => 'required|string',
            'shipping_address.city' => 'nullable|string',
            'shipping_address.district' => 'nullable|string',
            'shipping_address.ward' => 'nullable|string',
            'payment_method' => 'required|string|in:cod,vnpay,banking',
            'notes' => 'nullable|string',
        ]);

        $cart = Cart::where('session_id', $validated['session_id'])
            ->with(['items.variant.product'])
            ->first();

        if (! $cart || $cart->items->isEmpty()) {
            return response()->json([
                'message' => 'Giỏ hàng trống hoặc không tồn tại',
            ], 422);
        }

        return DB::transaction(function () use ($validated, $cart) {
            // 1. Find or create customer
            $customer = Customer::firstOrCreate(
                ['phone' => $validated['customer_phone']],
                [
                    'name' => $validated['customer_name'],
                    'email' => $validated['customer_email'] ?? null,
                    'default_address' => $validated['shipping_address'],
                ]
            );

            // 2. Validate & deduct stock
            $subtotal = 0;
            $orderItemsData = [];

            foreach ($cart->items as $item) {
                /** @var ProductVariant $variant */
                // Lock variant row for update to prevent race conditions
                $variant = ProductVariant::where('id', $item->variant_id)->lockForUpdate()->first();

                if (! $variant || ! $variant->is_active) {
                    throw new \Exception("Sản phẩm {$item->variant->product->name} không còn kinh doanh.");
                }

                if ($variant->stock_quantity < $item->quantity) {
                    throw new \Exception("Sản phẩm {$item->variant->product->name} ({$variant->sku}) không đủ tồn kho (còn {$variant->stock_quantity}).");
                }

                $variant->decrement('stock_quantity', $item->quantity);

                $itemPrice = (float) $variant->price;
                $lineTotal = $itemPrice * $item->quantity;
                $subtotal += $lineTotal;

                $orderItemsData[] = [
                    'variant_id' => $variant->id,
                    'product_name' => $item->variant->product->name,
                    'variant_title' => $variant->sku,
                    'sku' => $variant->sku,
                    'price' => $itemPrice,
                    'quantity' => $item->quantity,
                    'total' => $lineTotal,
                    'options_snapshot' => $variant->options_summary,
                ];
            }

            // 3. Create Order
            $orderNumber = 'ORD-' . strtoupper(Str::random(4)) . '-' . date('YmdHis');
            $shippingTotal = 0; // Free shipping or flat
            $grandTotal = $subtotal + $shippingTotal;

            $order = Order::create([
                'order_number' => $orderNumber,
                'customer_id' => $customer->id,
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'customer_email' => $validated['customer_email'] ?? null,
                'status' => 'open',
                'financial_status' => $validated['payment_method'] === 'cod' ? 'pending' : 'paid',
                'fulfillment_status' => 'unfulfilled',
                'payment_method' => $validated['payment_method'],
                'subtotal' => $subtotal,
                'discount_total' => 0,
                'shipping_total' => $shippingTotal,
                'grand_total' => $grandTotal,
                'shipping_address' => $validated['shipping_address'],
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($orderItemsData as $itemData) {
                $order->items()->create($itemData);
            }

            // 4. Clear Cart
            $cart->items()->delete();
            $cart->delete();

            $order->load('items');

            return response()->json([
                'message' => 'Đặt hàng thành công!',
                'order' => $order,
            ], 201);
        });
    }

    public function showOrder(string $orderNumber): JsonResponse
    {
        $order = Order::where('order_number', $orderNumber)
            ->with(['items.variant.product.thumbnail.media'])
            ->firstOrFail();

        return response()->json([
            'tenant' => tenant('id'),
            'order' => $order,
        ]);
    }
}
