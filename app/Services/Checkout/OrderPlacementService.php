<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\BankHubConnection;
use App\Models\Cart;
use App\Models\CheckoutQuote;
use App\Models\CheckoutSubmission;
use App\Models\Customer;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Services\BankHubService;
use App\Services\InventoryService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Turns a verified quote into an order.
 *
 * Everything that decides money or stock happens inside one database
 * transaction: the cart and coupon are locked, the quote is recomputed and
 * compared, stock is reserved row-by-row, the order is written, the coupon is
 * redeemed once and the quote is consumed. A client can never supply a price.
 *
 * A stale quote is *not* an exception: throwing would roll back the replacement
 * quote it wants to hand back. `place()` returns a typed result instead.
 */
class OrderPlacementService
{
    public function __construct(
        private readonly QuoteService $quotes,
        private readonly InventoryService $inventory,
        private readonly BankHubService $bankHub,
    ) {}

    /**
     * @return array{status: string, order?: Order, payment_token?: ?string, quote?: array}
     *
     * @throws CheckoutException for validation failures that must be rolled back.
     */
    public function place(array $intent, ?CheckoutQuote $quote, string $idempotencyKey, ?int $submissionId = null, ?Customer $customer = null): array
    {
        $sessionId = (string) $intent['session_id'];
        $couponCode = $intent['coupon_code'] ?? null;

        // 1. Recompute + reserve in a transaction that is allowed to commit the
        //    replacement quote when the customer's snapshot is out of date.
        try {
            $outcome = DB::transaction(function () use ($intent, $quote, $sessionId, $couponCode, $idempotencyKey, $submissionId, $customer) {
                /** @var Cart|null $cart */
                $cart = Cart::query()->where('session_id', $sessionId)->lockForUpdate()->first();
                $cart?->load('items.variant.product');

                if ($cart === null || $cart->items->isEmpty()) {
                    throw new CheckoutException('cart_empty', 'Giỏ hàng trống hoặc không tồn tại');
                }

                $computed = $this->quotes->compute($cart, $couponCode, true);

                if ($quote !== null && ! $this->quotes->isCurrent($quote, $computed)) {
                    // Persist the replacement inside THIS transaction so it
                    // survives the early return, then stop before any side effect.
                    $fresh = $this->quotes->persist($computed, $sessionId);

                    return [
                        'status' => 'stale',
                        'quote' => $this->quotes->present($fresh['quote'], $fresh['token'], [
                            'reason' => 'quote_stale',
                            'previous_grand_total' => Money::toDecimal($quote->grand_total_dong),
                        ]),
                    ];
                }

                if ($quote === null) {
                    $persisted = $this->quotes->persist($computed, $sessionId);
                    $quote = $persisted['quote'];
                }

                return $this->commitOrder($intent, $quote, $computed, $cart, $idempotencyKey, $submissionId, $customer);
            });
        } catch (Throwable $exception) {
            throw $this->translate($exception);
        }

        if ($outcome['status'] === 'created') {
            return $outcome;
        }

        return $outcome;
    }

    /**
     * Replay an order that a previous submission with the same key produced.
     */
    public function replay(int $orderId): ?Order
    {
        return Order::query()->with(['items', 'bankHubPayment'])->find($orderId);
    }

    /**
     * All side effects for a fresh, current quote. Runs inside the caller's
     * transaction so stock reservation and order writes are atomic.
     */
    private function commitOrder(array $intent, CheckoutQuote $quote, array $computed, Cart $cart, string $idempotencyKey, ?int $submissionId, ?Customer $customer = null): array
    {
        $grandTotalDong = (int) $computed['grand_total_dong'];

        // Resolve banking eligibility before any side effect, so a rejected
        // payment method never consumes stock or the cart.
        $connection = null;

        if ($intent['payment_method'] === 'banking') {
            if ($grandTotalDong <= 0) {
                throw new CheckoutException(
                    'quote_not_payable',
                    'Tổng tiền đơn hàng phải lớn hơn 0 để thanh toán qua SePay.',
                    ['reason' => 'quote_not_payable'],
                );
            }

            $connection = $this->bankHub->checkoutConnection();

            if ($connection === null) {
                throw new CheckoutException(
                    'payment_method_unavailable',
                    'Cửa hàng chưa sẵn sàng nhận thanh toán qua SePay.',
                );
            }
        }

        $orderNumber = 'ORD-'.strtoupper(Str::random(4)).'-'.date('YmdHis');

        if ($customer === null) {
            // A guest may only reuse a profile that is not linked to an
            // account. Matching a linked row by phone or email would hand the
            // guest someone else's history.
            $customer = Customer::firstOrCreate(
                [
                    'phone' => $intent['customer_phone'],
                    'customer_account_id' => null,
                ],
                [
                    'name' => $intent['customer_name'],
                    'email' => $intent['customer_email'] ?? null,
                    'default_address' => $intent['shipping_address'],
                ]
            );
        }

        // Reserve every line first: the reservation locks each level row, so a
        // concurrent attempt for the last unit fails here, not after the order.
        foreach ($computed['lines'] as $line) {
            $this->inventory->reserve((int) $line['variant_id'], (int) $line['quantity'], $orderNumber);
        }

        $order = Order::create([
            'order_number' => $orderNumber,
            'customer_id' => $customer->id,
            'customer_name' => $intent['customer_name'],
            'customer_phone' => $intent['customer_phone'],
            'customer_email' => $intent['customer_email'] ?? null,
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => $intent['payment_method'],
            'subtotal' => Money::toDecimal((int) $computed['subtotal_dong']),
            'discount_total' => Money::toDecimal((int) $computed['discount_dong']),
            'shipping_total' => Money::toDecimal((int) $computed['shipping_dong']),
            'grand_total' => Money::toDecimal($grandTotalDong),
            'shipping_address' => $intent['shipping_address'],
            'notes' => $intent['notes'] ?? null,
            'checkout_quote_id' => $quote->id,
            'shipping_policy' => $computed['shipping_policy'],
            'tax_profile' => $computed['tax_profile'],
            'discount_snapshot' => $computed['discount_snapshot'],
            'pricing_snapshot' => [
                'currency' => $computed['currency'],
                'fingerprint' => $computed['fingerprint'],
                'subtotal_dong' => $computed['subtotal_dong'],
                'discount_dong' => $computed['discount_dong'],
                'shipping_dong' => $computed['shipping_dong'],
                'tax_dong' => $computed['tax_dong'],
                'grand_total_dong' => $grandTotalDong,
                'lines' => $computed['lines'],
            ],
            'idempotency_key_hash' => hash('sha256', $idempotencyKey),
        ]);

        foreach ($computed['lines'] as $line) {
            $order->items()->create([
                'variant_id' => $line['variant_id'],
                'product_name' => $line['product_name'],
                'variant_title' => $line['sku'],
                'sku' => $line['sku'],
                'price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'total' => Money::toDecimal($line['line_total_dong']),
                'discount_dong' => $line['discount_dong'] ?? 0,
                'line_net_dong' => $line['line_net_dong'] ?? $line['line_total_dong'],
                'options_snapshot' => $line['options_snapshot'],
            ]);
        }

        if ($computed['discount_snapshot'] !== null) {
            $snapshot = $computed['discount_snapshot'];
            DiscountRedemption::create([
                'discount_id' => $snapshot['discount_id'],
                'order_id' => $order->id,
                'code' => $snapshot['code'],
                'type' => $snapshot['type'],
                'value' => $snapshot['value'],
                'amount_dong' => $snapshot['amount_dong'],
            ]);
        }

        $quote->update(['status' => 'confirmed', 'order_id' => $order->id]);

        $paymentToken = null;

        if ($intent['payment_method'] === 'banking') {
            $paymentToken = $this->createBankHubPayment($order, $grandTotalDong, $connection);
        }

        $cart->items()->delete();
        $cart->delete();

        // Complete the submission inside the SAME transaction as the order, so a
        // committed order always has a durable replay pointer (and a rolled-back
        // attempt never leaves a dangling "processing" row that misreports).
        if ($submissionId !== null) {
            $submission = CheckoutSubmission::query()->whereKey($submissionId)->lockForUpdate()->first();

            if ($submission !== null) {
                $submission->update([
                    'order_id' => $order->id,
                    'quote_id' => $quote->id,
                    'status' => 'completed',
                ]);
            }
        }

        return [
            'status' => 'created',
            'order' => $order->load('items'),
            'payment_token' => $paymentToken,
        ];
    }

    private function createBankHubPayment(Order $order, int $amountVnd, ?BankHubConnection $connection): string
    {
        if ($connection === null) {
            throw new CheckoutException(
                'payment_method_unavailable',
                'Cửa hàng chưa sẵn sàng nhận thanh toán qua SePay.',
            );
        }

        $nonce = bin2hex(random_bytes(32));
        $token = hash_hmac('sha256', $nonce, (string) config('app.key'));

        $order->bankHubPayment()->create([
            'token_hash' => hash('sha256', $token),
            'token_nonce' => $nonce,
            'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(bin2hex(random_bytes(8))),
            'amount_vnd' => $amountVnd,
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
        ]);

        return $token;
    }

    /**
     * Map internal failures to explicit checkout errors. Only the reservation
     * service's own sentinel becomes a stock error; anything else is surfaced
     * as an unexpected failure instead of being mislabelled.
     */
    private function translate(Throwable $exception): Throwable
    {
        if ($exception instanceof CheckoutException) {
            return $exception;
        }

        if ($exception instanceof RuntimeException) {
            if ($exception->getMessage() === 'INSUFFICIENT_AVAILABLE') {
                return new CheckoutException(
                    'line_insufficient_stock',
                    'Một sản phẩm trong giỏ không còn đủ tồn kho.',
                );
            }

            if ($exception->getMessage() === 'NO_INVENTORY_LOCATION') {
                return new CheckoutException(
                    'inventory_not_configured',
                    'Cửa hàng chưa cấu hình kho hàng để bán.',
                );
            }
        }

        return $exception;
    }
}
