<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\VNPayService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class TenantCheckoutController extends Controller
{
    public function placeOrder(Request $request, VNPayService $vnPayService): JsonResponse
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
            'shipping_address.province_code' => 'nullable|integer',
            'shipping_address.ward_code' => 'nullable|integer',
            'payment_method' => 'required|string|in:cod,vnpay,banking',
            'bank_code' => 'nullable|string',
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

        $result = DB::transaction(function () use ($validated, $cart, $vnPayService) {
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
                    $message = "Sản phẩm {$item->variant->product->name} không còn kinh doanh.";
                    throw new HttpResponseException(response()->json([
                        'message' => $message,
                        'errors' => ['cart' => [$message]],
                    ], 422));
                }

                if ($variant->stock_quantity < $item->quantity) {
                    $message = "Sản phẩm {$item->variant->product->name} ({$variant->sku}) không đủ tồn kho (còn {$variant->stock_quantity}).";
                    throw new HttpResponseException(response()->json([
                        'message' => $message,
                        'errors' => ['cart' => [$message]],
                    ], 422));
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
                'financial_status' => 'pending',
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

            $paymentUrl = null;
            if ($validated['payment_method'] === 'vnpay') {
                $orderInfo = "Thanh toan don hang {$orderNumber}";
                $paymentUrl = $vnPayService->createPaymentUrl(
                    $orderNumber,
                    $grandTotal,
                    $orderInfo,
                    request()->ip(),
                    $validated['bank_code'] ?? null
                );
            }

            return [
                'order' => $order,
                'payment_url' => $paymentUrl,
            ];
        });

        if ($result['order']->customer_email) {
            try {
                Mail::to($result['order']->customer_email)
                    ->queue(new OrderConfirmationMail($result['order']));
            } catch (\Throwable $e) {
                Log::warning('Order confirmation mail failed to queue', [
                    'order' => $result['order']->order_number,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Đặt hàng thành công!',
            'order' => $result['order'],
            'payment_url' => $result['payment_url'],
        ], 201);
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

    /**
     * Xử lý xác thực phản hồi thanh toán từ VNPAY (Frontend redirect hoặc API)
     */
    public function handleVNPayCallback(Request $request, VNPayService $vnPayService): JsonResponse
    {
        $inputData = $request->all();

        if (empty($inputData['vnp_TxnRef']) || ! $vnPayService->verifyResponse($inputData)) {
            return response()->json([
                'success' => false,
                'message' => 'Chữ ký không hợp lệ',
            ], 400);
        }

        $orderNumber = $inputData['vnp_TxnRef'];
        $responseCode = $inputData['vnp_ResponseCode'] ?? null;
        $transactionStatus = $inputData['vnp_TransactionStatus'] ?? null;
        $amount = isset($inputData['vnp_Amount']) ? ((float) $inputData['vnp_Amount']) / 100 : 0;

        $order = Order::where('order_number', $orderNumber)->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn hàng không tồn tại',
            ], 404);
        }

        if ($responseCode === '00' && $transactionStatus === '00') {
            $order->update([
                'financial_status' => 'paid',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Thanh toán VNPAY thành công',
                'order' => $order,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Giao dịch VNPAY không thành công hoặc bị hủy',
            'order' => $order,
            'response_code' => $responseCode,
        ], 422);
    }
}
