<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\PlaceOrderRequest;
use App\Http\Requests\Tenant\QuoteRequest;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\BankHubService;
use App\Services\Checkout\QuoteService;
use App\Services\VNPayService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantCheckoutController extends Controller
{
    public function __construct(
        private readonly QuoteService $quotes,
    ) {}

    /**
     * Authoritative, expiring pricing snapshot for the cart.
     */
    public function quote(QuoteRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sessionId = (string) $validated['session_id'];

        $cart = Cart::query()->where('session_id', $sessionId)->first();

        if ($cart === null) {
            throw ValidationException::withMessages(['session_id' => ['Giỏ hàng trống hoặc không tồn tại']]);
        }

        return $this->respondQuote(fn () => $this->quotes->compute($cart, $validated['coupon_code'] ?? null), $sessionId);
    }

    public function placeOrder(PlaceOrderRequest $request, BankHubService $bankHub): JsonResponse
    {
        $validated = $request->validated();
        $paymentMethod = $validated['payment_method'];

        $connection = null;
        if ($paymentMethod === 'banking') {
            $connection = $bankHub->checkoutConnection();
            if (! $connection) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Cửa hàng chưa sẵn sàng nhận thanh toán qua SePay.'],
                ]);
            }
        }

        $result = DB::transaction(function () use ($validated, $paymentMethod, $connection) {
            $cart = Cart::where('session_id', $validated['session_id'])->lockForUpdate()->first();
            $cart?->load('items.variant.product');
            if (! $cart || $cart->items->isEmpty()) {
                // Giữ nguyên 422 tự dựng của bản gốc.
                throw new HttpResponseException(response()->json([
                    'message' => 'Giỏ hàng trống hoặc không tồn tại',
                ], 422));
            }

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
                    // 422 với `errors.cart[]` — giữ nguyên shape tự dựng (middleware
                    // idempotency cache body này).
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
            $orderNumber = 'ORD-'.strtoupper(Str::random(4)).'-'.date('YmdHis');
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

            $bankHubPaymentToken = null;

            if ($paymentMethod === 'banking') {
                $amountVnd = (int) round((float) $grandTotal);
                if ($grandTotal <= 0
                    || abs((float) $grandTotal - $amountVnd) > 0.00001
                    || $amountVnd > 999999999999) {
                    throw ValidationException::withMessages([
                        'payment_method' => ['Tổng tiền đơn hàng phải là số nguyên VND hợp lệ để thanh toán qua SePay.'],
                    ]);
                }

                $token = bin2hex(random_bytes(32));

                $order->bankHubPayment()->create([
                    'token_hash' => hash('sha256', $token),
                    'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(bin2hex(random_bytes(8))),
                    'amount_vnd' => $amountVnd,
                    'account_xid' => $connection->account_xid,
                    'bank_bin' => $connection->bank_bin,
                    'bank_name' => $connection->bank_name,
                    'account_number' => $connection->account_number,
                    'account_holder' => $connection->account_holder,
                ]);

                $bankHubPaymentToken = $token;
            }

            return [
                'order' => $order,
                'payment_url' => null,
                'bank_hub_payment_token' => $bankHubPaymentToken,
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

        $meta = ['payment_url' => $result['payment_url']];
        $headers = [];
        if ($result['bank_hub_payment_token'] !== null) {
            $meta['bank_hub_payment_token'] = $result['bank_hub_payment_token'];
            $headers['Cache-Control'] = 'no-store';
        }

        return ApiResponse::entity(
            OrderResource::make($result['order']),
            'Đặt hàng thành công!',
            $meta,
            201,
            $headers,
        );
    }

    private function respondQuote(callable $compute, string $sessionId): JsonResponse
    {
        try {
            $computed = $compute();
            $persisted = $this->quotes->persist($computed, $sessionId);

            return ApiResponse::entity(
                $this->quotes->present($persisted['quote'], $persisted['token']),
                'Đã tính giá đơn hàng.',
                [],
                200,
                ['Cache-Control' => 'no-store'],
            );
        } catch (CheckoutException $exception) {
            return $this->checkoutError($exception);
        }
    }

    /**
     * Map a failed checkout to its HTTP shape, preserving the legacy bodies that
     * older clients and cached idempotency entries rely on.
     */
    private function checkoutError(CheckoutException $exception): JsonResponse
    {
        $context = $exception->context;
        unset($context['reason']);

        if ($exception->reason === 'cart_empty') {
            throw new HttpResponseException(response()->json([
                'message' => 'Giỏ hàng trống hoặc không tồn tại',
            ], 422));
        }

        // Banking availability keeps its historical `payment_method` validation
        // error shape so existing clients and tests still match.
        if ($exception->reason === 'payment_method_unavailable') {
            throw ValidationException::withMessages([
                'payment_method' => ['Cửa hàng chưa sẵn sàng nhận thanh toán qua SePay.'],
            ]);
        }

        if ($exception->reason === 'quote_not_payable') {
            throw ValidationException::withMessages([
                'payment_method' => ['Tổng tiền đơn hàng phải là số nguyên VND hợp lệ để thanh toán qua SePay.'],
            ]);
        }

        $message = $exception->getMessage();

        throw new HttpResponseException(response()->json(array_merge([
            'message' => $message,
            'code' => $exception->reason,
            'errors' => ['cart' => [$message]],
        ], $context), $exception->status));
    }

    public function showOrder(string $orderNumber): JsonResponse
    {
        $order = Order::where('order_number', $orderNumber)
            ->with(['items.variant.product.thumbnail.media'])
            ->firstOrFail();

        return ApiResponse::entity(
            OrderResource::make($order),
            null,
            ['tenant' => tenant('id')],
        );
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

        $order = Order::where('order_number', $orderNumber)->where('payment_method', 'vnpay')->first();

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

            // Dạng D (protocol): frontend đọc thẳng `success`/`message`/`order`
            // để hiển thị trang kết quả, nên giữ PHẲNG.
            return response()->json([
                'success' => true,
                'message' => 'Thanh toán VNPAY thành công',
                'order' => OrderResource::make($order),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Giao dịch VNPAY không thành công hoặc bị hủy',
            'order' => OrderResource::make($order),
            'response_code' => $responseCode,
        ], 422);
    }
}
