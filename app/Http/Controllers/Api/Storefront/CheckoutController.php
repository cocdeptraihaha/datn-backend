<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\PersistedAccessToken;
use App\Http\Requests\Tenant\PlaceOrderRequest;
use App\Http\Requests\Tenant\QuoteRequest;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Services\Checkout\CheckoutSubmissionService;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\OrderPlacementService;
use App\Services\Checkout\QuoteService;
use App\Services\Checkout\SalesEntitlementService;
use App\Services\Customer\CustomerSessionService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly QuoteService $quotes,
        private readonly DiscountService $discounts,
        private readonly OrderPlacementService $placement,
        private readonly CheckoutSubmissionService $submissions,
        private readonly CustomerSessionService $customers,
        private readonly SalesEntitlementService $sales,
    ) {}

    /**
     * Authoritative, expiring pricing snapshot for the cart.
     */
    public function quote(QuoteRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sessionId = (string) $validated['session_id'];

        try {
            $this->sales->assertActive();
        } catch (CheckoutException $exception) {
            return $this->checkoutError($exception);
        }

        $cart = Cart::query()->where('session_id', $sessionId)->first();

        if ($cart === null) {
            throw ValidationException::withMessages(['session_id' => ['Giỏ hàng trống hoặc không tồn tại']]);
        }

        $customer = $this->resolveCheckoutCustomer($request);

        return $this->respondQuote(fn () => $this->quotes->compute($cart, $validated['coupon_code'] ?? null, customer: $customer, contact: $validated), $sessionId, $customer, $validated);
    }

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
            return $this->placeWithoutSubmission($validated, $sessionId, $customer);
        }

        $begin = $this->submissions->begin($scopeHash, $requestHash, null);

        if ($begin['conflict']) {
            return response()->json([
                'message' => 'Khóa chống lặp đã được dùng cho một đơn khác. Vui lòng đặt lại đơn mới.',
                'code' => 'idempotency_key_conflict',
            ], 409);
        }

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

        // The matching completed replay above is allowed after entitlement
        // expires. Only a *new* sale needs a current plan. A blocked attempt
        // must not leave an uncompleted idempotency submission.
        try {
            $this->sales->assertActive();
        } catch (CheckoutException $exception) {
            $this->submissions->release((int) $begin['submission']->id);

            return $this->checkoutError($exception);
        }

        $quote = $this->quotes->findUsable($validated['quote_token'] ?? null, $sessionId);

        if (($validated['quote_token'] ?? null) !== null && $quote === null) {
            return $this->quoteExpiredResponse();
        }

        try {
            $result = $this->placement->place($validated, $quote, $idempotencyKey, (int) $begin['submission']->id, $customer);
        } catch (CheckoutException $exception) {
            $this->submissions->release((int) $begin['submission']->id);

            return $this->checkoutError($exception);
        }

        if ($result['status'] === 'stale') {
            // The submission row is deliberately kept: re-confirming a repriced
            // quote requires a NEW Idempotency-Key. Reusing the old key must not
            // silently rebind to the new quote (and never to a placed order).
            return $this->quoteStaleResponse($result['quote']);
        }

        return $this->orderResponse($result['order'], $result['payment_token'] ?? null, 201);
    }

    /**
     * Legacy path: no Idempotency-Key, so we keep the historical behaviour and
     * simply create the order from a self-built quote.
     */
    private function placeWithoutSubmission(array $validated, string $sessionId, ?Customer $customer = null): JsonResponse
    {
        try {
            $this->sales->assertActive();
        } catch (CheckoutException $exception) {
            return $this->checkoutError($exception);
        }

        $quote = $this->quotes->findUsable($validated['quote_token'] ?? null, $sessionId);

        if (($validated['quote_token'] ?? null) !== null && $quote === null) {
            return $this->quoteExpiredResponse();
        }

        try {
            $result = $this->placement->place($validated, $quote, '', null, $customer);
        } catch (CheckoutException $exception) {
            return $this->checkoutError($exception);
        }

        if ($result['status'] === 'stale') {
            return $this->quoteStaleResponse($result['quote']);
        }

        return $this->orderResponse($result['order'], $result['payment_token'] ?? null, 201);
    }

    private function quoteExpiredResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Phiên giá đã hết hạn. Vui lòng tải lại giá và xác nhận lại đơn hàng.',
            'code' => 'quote_expired',
        ], 409);
    }

    private function quoteStaleResponse(mixed $quote): JsonResponse
    {
        return response()->json([
            'message' => 'Giá hoặc khuyến mãi đã thay đổi. Vui lòng xác nhận lại đơn hàng.',
            'code' => 'quote_stale',
            'data' => $quote,
        ], 409);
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

        if (! $account instanceof CustomerAccount) {
            abort(403, 'Forbidden.');
        }

        $token = PersistedAccessToken::from($account->currentAccessToken());

        if ($token === null) {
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

    private function respondQuote(callable $compute, string $sessionId, ?Customer $customer = null, array $contact = []): JsonResponse
    {
        try {
            $computed = $compute();
            $this->sales->assertActive();
            $persisted = $this->quotes->persist($computed, $sessionId);

            // Suggestions are optional: rollout lag in one tenant must not block checkout.
            try {
                $suggestion = $this->discounts->bestPublicFor($computed['subtotal_dong'], $computed['discount_dong'], $customer, $contact);
            } catch (QueryException $exception) {
                report($exception);
                $suggestion = null;
            }

            return ApiResponse::entity(
                $this->quotes->present($persisted['quote'], $persisted['token'], [
                    'recommended_coupon' => $suggestion,
                ]),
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
}
