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
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\PaymentReconciliation;
use App\Services\Checkout\CheckoutSubmissionService;
use App\Services\Checkout\OrderPlacementService;
use App\Services\Checkout\QuoteService;
use App\Services\Customer\CustomerSessionService;
use App\Services\Orders\PaymentNoticeService;
use App\Services\Tenant\DashboardCache;
use App\Services\VNPayService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class TenantCheckoutController extends Controller
{
    public function __construct(
        private readonly QuoteService $quotes,
        private readonly OrderPlacementService $placement,
        private readonly CheckoutSubmissionService $submissions,
        private readonly CustomerSessionService $customers,
        private readonly PaymentNoticeService $notices,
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

    /**
     * Place an order from the cart, optionally confirming a previously quoted snapshot.
     */
    public function placeOrder(PlaceOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sessionId = (string) $validated['session_id'];
        $idempotencyKey = (string) ($request->header('Idempotency-Key') ?? '');

        $customer = $this->resolveCheckoutCustomer($request);

        try {
            $scopeHash = $this->submissions->scopeHash(
                (string) tenant('id'),
                $customer?->id,
                $sessionId,
                $idempotencyKey === '' ? null : $idempotencyKey,
            );
            $requestHash = $this->submissions->requestHash($validated);
        } catch (CheckoutException $exception) {
            // No key supplied: legacy clients keep working without replay safety.
            return $this->placeWithoutSubmission($validated, $sessionId, $customer);
        }

        $begin = $this->submissions->begin($scopeHash, $requestHash, null);

        if ($begin['conflict']) {
            return response()->json([
                'message' => 'Khóa chống lặp đã được dùng cho một đơn khác. Vui lòng đặt lại đơn mới.',
                'code' => 'idempotency_key_conflict',
            ], 409);
        }

        // A retry that arrives while the first attempt is still in flight (no
        // order yet) must not become a second order. A freshly created
        // submission is marked `created`, so this only fires for a real retry.
        if (! $begin['created'] && $begin['replay_order_id'] === null) {
            return response()->json([
                'message' => 'Đơn hàng đang được xử lý. Vui lòng thử lại sau giây lát.',
                'code' => 'submission_in_progress',
            ], 409);
        }

        if ($begin['replay_order_id'] !== null) {
            $order = $this->placement->replay((int) $begin['replay_order_id']);

            if ($order !== null) {
                // Replay returns the same order and re-derives the same QR token
                // (the raw token is never stored), but must not resend the email.
                $paymentToken = $order->bankHubPayment?->deriveRawToken();

                return $this->orderResponse($order, $paymentToken, 201, notify: false);
            }
        }

        $quote = $this->quotes->findUsable($validated['quote_token'] ?? null, $sessionId);

        if (($validated['quote_token'] ?? null) !== null && $quote === null) {
            return response()->json([
                'message' => 'Phiên giá đã hết hạn. Vui lòng tải lại giá và xác nhận lại đơn hàng.',
                'code' => 'quote_expired',
            ], 409);
        }

        try {
            $result = $this->placement->place($validated, $quote, $idempotencyKey, (int) $begin['submission']->id, $customer);
        } catch (CheckoutException $exception) {
            // No order exists, so the same key may retry once the payload is
            // fixed (e.g. a corrected coupon). This is safe: nothing was placed.
            $this->submissions->release((int) $begin['submission']->id);

            return $this->checkoutError($exception);
        }

        if ($result['status'] === 'stale') {
            // The submission row is deliberately kept: re-confirming a repriced
            // quote requires a NEW Idempotency-Key. Reusing the old key must not
            // silently rebind to the new quote (and never to a placed order).
            return response()->json([
                'message' => 'Giá hoặc khuyến mãi đã thay đổi. Vui lòng xác nhận lại đơn hàng.',
                'code' => 'quote_stale',
                'data' => $result['quote'],
            ], 409);
        }

        return $this->orderResponse($result['order'], $result['payment_token'] ?? null, 201);
    }

    /**
     * Legacy path: no Idempotency-Key, so we keep the historical behaviour and
     * simply create the order from a self-built quote.
     */
    private function placeWithoutSubmission(array $validated, string $sessionId, ?Customer $customer = null): JsonResponse
    {
        $quote = $this->quotes->findUsable($validated['quote_token'] ?? null, $sessionId);

        if (($validated['quote_token'] ?? null) !== null && $quote === null) {
            return response()->json([
                'message' => 'Phiên giá đã hết hạn. Vui lòng tải lại giá và xác nhận lại đơn hàng.',
                'code' => 'quote_expired',
            ], 409);
        }

        try {
            $result = $this->placement->place($validated, $quote, '', null, $customer);
        } catch (CheckoutException $exception) {
            return $this->checkoutError($exception);
        }

        if ($result['status'] === 'stale') {
            return response()->json([
                'message' => 'Giá hoặc khuyến mãi đã thay đổi. Vui lòng xác nhận lại đơn hàng.',
                'code' => 'quote_stale',
                'data' => $result['quote'],
            ], 409);
        }

        return $this->orderResponse($result['order'], $result['payment_token'] ?? null, 201);
    }

    /**
     * Resolve the signed-in customer for this tenant, or null for a guest.
     *
     * The Sanctum guard already rejects expired and revoked tokens. A live
     * token must belong to a CustomerAccount, be a persisted personal token,
     * carry the customer ability and be scoped to the current tenant; the
     * payload's email or phone never decides ownership.
     */
    private function resolveCheckoutCustomer(Request $request): ?Customer
    {
        if ($request->bearerToken() === null) {
            return null;
        }

        $account = $request->user('sanctum');

        if ($account === null) {
            abort(401, 'Unauthenticated.');
        }

        // Actor first: currentAccessToken is only called on CustomerAccount.
        if (! $account instanceof CustomerAccount) {
            abort(403, 'Forbidden.');
        }

        $token = $account->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            abort(403, 'Forbidden.');
        }

        if (! in_array('customer', $token->abilities ?? [], true)) {
            abort(403, 'Forbidden.');
        }

        $tenantId = (string) tenant('id');

        if (! in_array('tenant:'.$tenantId, $token->abilities ?? [], true)) {
            abort(403, 'Forbidden.');
        }

        return $this->customers->tenantCustomerFor($account);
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

    private function orderResponse(Order $order, ?string $paymentToken, int $status, bool $notify = true): JsonResponse
    {
        if ($notify && $order->customer_email) {
            try {
                Mail::to($order->customer_email)->queue(new OrderConfirmationMail($order));
            } catch (\Throwable $exception) {
                Log::warning('Order confirmation mail failed to queue', [
                    'order' => $order->order_number,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $meta = ['payment_url' => null];
        $headers = [];

        if ($paymentToken !== null) {
            $meta['bank_hub_payment_token'] = $paymentToken;
            $headers['Cache-Control'] = 'no-store';
        }

        // A new order changes booked counts and stock, so the merchant dashboard
        // must not serve its cached snapshot afterwards.
        DashboardCache::forget();

        return ApiResponse::entity(
            OrderResource::make($order),
            'Đặt hàng thành công!',
            $meta,
            $status,
            $headers,
        );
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

        $orderNumber = (string) $inputData['vnp_TxnRef'];
        $responseCode = (string) ($inputData['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string) ($inputData['vnp_TransactionStatus'] ?? '');
        $transactionId = trim((string) ($inputData['vnp_TransactionNo'] ?? ''));

        $order = Order::where('order_number', $orderNumber)->where('payment_method', 'vnpay')->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn hàng không tồn tại',
            ], 404);
        }

        if ($responseCode !== '00' || $transactionStatus !== '00') {
            return response()->json([
                'success' => false,
                'message' => 'Giao dịch VNPAY không thành công hoặc bị hủy',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        if ($transactionId === '') {
            $this->recordVnpayReconciliation($order, 'missing_transaction', null, null, $responseCode);

            return response()->json([
                'success' => false,
                'message' => 'Giao dịch VNPAY thiếu mã giao dịch',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        $amount = $this->vnpayAmountDong($inputData['vnp_Amount'] ?? null);
        $expected = $order->grandTotalDong();

        if ($amount === null || $amount !== $expected) {
            $this->recordVnpayReconciliation($order, 'amount_mismatch', $transactionId, $amount, $responseCode);

            return response()->json([
                'success' => false,
                'message' => 'Số tiền VNPAY không khớp với đơn hàng',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        $result = DB::transaction(function () use ($order, $transactionId, $responseCode, $amount) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->financial_status === 'paid') {
                if ($locked->vnpay_transaction_id === $transactionId) {
                    return ['state' => 'replayed', 'order' => $locked];
                }

                $this->recordVnpayReconciliation($locked, 'duplicate', $transactionId, $amount, $responseCode);

                return ['state' => 'duplicate', 'order' => $locked];
            }

            if ($locked->status === 'cancelled' || $locked->financial_status !== 'pending') {
                $this->recordVnpayReconciliation($locked, 'order_not_pending', $transactionId, $amount, $responseCode);

                return ['state' => 'not_pending', 'order' => $locked];
            }

            $locked->update([
                'financial_status' => 'paid',
                'vnpay_transaction_id' => $transactionId,
                'vnpay_response_code' => $responseCode,
                'vnpay_paid_at' => now(),
            ]);

            $this->notices->notify($locked, 'paid', $transactionId);

            return ['state' => 'paid', 'order' => $locked];
        });

        if ($result['state'] === 'paid' || $result['state'] === 'replayed') {
            return response()->json([
                'success' => true,
                'message' => 'Thanh toán VNPAY thành công',
                'order' => OrderResource::make($result['order']),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Giao dịch VNPAY không hợp lệ hoặc đã được xử lý',
            'order' => OrderResource::make($result['order']),
            'response_code' => $responseCode,
        ], 422);
    }

    private function vnpayAmountDong(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/\A\d{1,15}\z/', $value) !== 1) {
            return null;
        }

        $cents = (int) $value;

        return $cents % 100 === 0 ? intdiv($cents, 100) : null;
    }

    private function recordVnpayReconciliation(
        Order $order,
        string $issue,
        ?string $transactionId,
        ?int $received,
        string $responseCode,
    ): void {
        $exists = PaymentReconciliation::query()
            ->where('source', 'vnpay')
            ->where('issue', $issue)
            ->where('transaction_id', $transactionId)
            ->where('order_id', $order->id)
            ->exists();

        if ($exists) {
            return;
        }

        PaymentReconciliation::create([
            'order_id' => $order->id,
            'source' => 'vnpay',
            'issue' => $issue,
            'transaction_id' => $transactionId,
            'expected_dong' => $order->grandTotalDong(),
            'received_dong' => $received,
            'payload' => ['response_code' => $responseCode],
            'status' => PaymentReconciliation::OPEN,
        ]);
    }
}
