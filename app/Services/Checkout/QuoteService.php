<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\Cart;
use App\Models\CheckoutQuote;
use App\Models\ProductVariant;
use App\Services\BankHubService;
use App\Services\InventoryService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds the authoritative, expiring checkout quote.
 *
 * A quote is derived only from server state (cart rows, live SKU prices,
 * inventory levels, discount rules). No price or total is ever taken from the
 * client. The fingerprint covers everything that can change the money, so a
 * later reprice can tell "same" from "different" without trusting the client.
 */
class QuoteService
{
    public const TTL_MINUTES = 30;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * Compute the current quote without persisting anything.
     *
     * @param  bool  $lockCoupon  hold the coupon row lock until the caller's transaction ends
     *
     * @throws CheckoutException when the cart is empty, a line is ineligible or a coupon is invalid.
     */
    public function compute(Cart $cart, ?string $couponCode, bool $lockCoupon = false): array
    {
        $cart->loadMissing('items.variant.product');
        $items = $cart->items->sortBy('id')->values();

        if ($items->isEmpty()) {
            throw new CheckoutException('cart_empty', 'Giỏ hàng trống hoặc không tồn tại');
        }

        $lineCents = [];
        $lines = [];

        foreach ($items as $item) {
            /** @var ProductVariant|null $variant */
            $variant = $item->variant;
            $product = $variant?->product;

            if ($variant === null || $product === null) {
                throw new CheckoutException('line_unavailable', 'Sản phẩm trong giỏ không còn tồn tại.');
            }

            if (! $variant->is_active || ! $product->is_active) {
                throw new CheckoutException(
                    'line_ineligible',
                    "Sản phẩm {$product->name} không còn kinh doanh.",
                );
            }

            $quantity = (int) $item->quantity;

            if ($quantity < 1) {
                throw new CheckoutException('line_quantity_invalid', "Số lượng của {$product->name} không hợp lệ.");
            }

            $available = $this->inventory->availableFor((int) $variant->id);

            if ($available < $quantity) {
                throw new CheckoutException(
                    'line_insufficient_stock',
                    "Sản phẩm {$product->name} ({$variant->sku}) không đủ tồn kho (còn {$available}).",
                );
            }

            $priced = CheckoutPricing::priceLine($variant, $quantity);
            $lineCents[] = $priced['line_cents'];

            $lines[] = [
                'variant_id' => (int) $variant->id,
                'product_name' => (string) $product->name,
                'sku' => (string) $variant->sku,
                'unit_price' => (string) $variant->price,
                'unit_price_dong' => $priced['unit_price_dong'],
                'quantity' => $quantity,
                'line_cents' => $priced['line_cents'],
                'legacy_fraction_present' => $priced['legacy_fraction_present'],
                'options_snapshot' => $variant->options_summary,
            ];
        }

        $allocation = CheckoutPricing::allocateSubtotal($lineCents);
        $subtotalDong = $allocation['total_dong'];

        foreach ($lines as $index => &$line) {
            $lineDong = $allocation['lines_dong'][$index];
            $line['line_total_dong'] = $lineDong;
            $line['rounding_adjustment_dong'] = $lineDong - Money::centsToDong($line['line_cents']);
        }
        unset($line);

        $discount = $lockCoupon
            ? $this->discounts->resolveLocked($couponCode, $subtotalDong)
            : $this->discounts->resolve($couponCode, $subtotalDong);
        $discountDong = $discount['amount_dong'] ?? 0;

        $lineTotals = array_map(fn (array $line): int => $line['line_total_dong'], $lines);
        $lineDiscounts = CheckoutPricing::allocateDiscount($discountDong, $lineTotals);

        foreach ($lines as $index => &$line) {
            $line['discount_dong'] = $lineDiscounts[$index] ?? 0;
            $line['line_net_dong'] = $line['line_total_dong'] - $line['discount_dong'];
        }
        unset($line);

        $shipping = ShippingPolicy::snapshot();
        $tax = TaxProfile::snapshot();

        $grandTotalDong = $subtotalDong - $discountDong + $shipping['amount_dong'] + $tax['amount_dong'];

        if ($grandTotalDong < 0) {
            throw new CheckoutException('total_negative', 'Tổng tiền đơn hàng không hợp lệ.');
        }

        $quote = [
            'currency' => 'VND',
            'lines' => $lines,
            'subtotal_dong' => $subtotalDong,
            'discount_dong' => $discountDong,
            'shipping_dong' => $shipping['amount_dong'],
            'tax_dong' => $tax['amount_dong'],
            'grand_total_dong' => $grandTotalDong,
            'discount_snapshot' => $discount,
            'shipping_policy' => $shipping,
            'tax_profile' => $tax,
        ];

        $quote['fingerprint'] = $this->fingerprint($quote, $couponCode);

        return $quote;
    }

    /**
     * Persist a computed quote and return it with its one-time raw token.
     */
    public function persist(array $computed, string $sessionId): array
    {
        $token = bin2hex(random_bytes(32));

        $quote = DB::transaction(function () use ($computed, $sessionId, $token) {
            $quote = CheckoutQuote::create([
                'token_hash' => hash('sha256', $token),
                'session_hash' => hash('sha256', $sessionId),
                'status' => 'open',
                'fingerprint' => $computed['fingerprint'],
                'currency' => $computed['currency'],
                'subtotal_dong' => $computed['subtotal_dong'],
                'discount_dong' => $computed['discount_dong'],
                'shipping_dong' => $computed['shipping_dong'],
                'tax_dong' => $computed['tax_dong'],
                'grand_total_dong' => $computed['grand_total_dong'],
                'discount_snapshot' => $computed['discount_snapshot'],
                'shipping_policy' => $computed['shipping_policy'],
                'tax_profile' => $computed['tax_profile'],
                'payload' => $computed,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]);

            foreach ($computed['lines'] as $line) {
                $quote->lines()->create([
                    'variant_id' => $line['variant_id'],
                    'product_name' => $line['product_name'],
                    'sku' => $line['sku'],
                    'unit_price_decimal' => $line['unit_price'],
                    'unit_price_dong' => $line['unit_price_dong'],
                    'quantity' => $line['quantity'],
                    'line_cents' => $line['line_cents'],
                    'line_total_dong' => $line['line_total_dong'],
                    'discount_dong' => $line['discount_dong'] ?? 0,
                    'line_net_dong' => $line['line_net_dong'] ?? $line['line_total_dong'],
                    'rounding_adjustment_dong' => $line['rounding_adjustment_dong'],
                    'legacy_fraction_present' => $line['legacy_fraction_present'],
                    'options_snapshot' => $line['options_snapshot'],
                ]);
            }

            return $quote;
        });

        return ['quote' => $quote, 'token' => $token];
    }

    /**
     * Resolve a client-supplied token within this tenant and session only.
     */
    public function findUsable(?string $token, string $sessionId): ?CheckoutQuote
    {
        if ($token === null || ! preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            return null;
        }

        return CheckoutQuote::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('session_hash', hash('sha256', $sessionId))
            ->where('status', 'open')
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * True when a stored quote's money still matches a freshly computed one.
     */
    public function isCurrent(CheckoutQuote $quote, array $computed): bool
    {
        return hash_equals($quote->fingerprint, $computed['fingerprint']);
    }

    /**
     * API representation. Decimal strings keep the legacy wire shape while the
     * integer đồng fields are the authoritative, exact values.
     */
    public function present(CheckoutQuote $quote, string $token, array $extra = []): array
    {
        $payload = $quote->payload ?? [];
        $lines = $payload['lines'] ?? [];

        return array_merge([
            'token' => $token,
            'status' => $quote->status,
            'currency' => $quote->currency,
            'expires_at' => $quote->expires_at?->toIso8601String(),
            'lines' => array_map(fn (array $line): array => [
                'variant_id' => $line['variant_id'],
                'product_name' => $line['product_name'],
                'sku' => $line['sku'],
                'unit_price' => $line['unit_price'],
                'unit_price_dong' => $line['unit_price_dong'],
                'quantity' => $line['quantity'],
                'line_total_dong' => $line['line_total_dong'],
                'discount_dong' => $line['discount_dong'] ?? 0,
                'line_net_dong' => $line['line_net_dong'] ?? $line['line_total_dong'],
                'rounding_adjustment_dong' => $line['rounding_adjustment_dong'],
                'legacy_fraction_present' => $line['legacy_fraction_present'],
                'options_snapshot' => $line['options_snapshot'],
            ], $lines),
            'subtotal' => Money::toDecimal($quote->subtotal_dong),
            'discount_total' => Money::toDecimal($quote->discount_dong),
            'shipping_total' => Money::toDecimal($quote->shipping_dong),
            'tax_total' => Money::toDecimal($quote->tax_dong),
            'grand_total' => Money::toDecimal($quote->grand_total_dong),
            'subtotal_dong' => $quote->subtotal_dong,
            'discount_dong' => $quote->discount_dong,
            'shipping_dong' => $quote->shipping_dong,
            'tax_dong' => $quote->tax_dong,
            'grand_total_dong' => $quote->grand_total_dong,
            'discount' => $quote->discount_snapshot,
            'shipping_policy' => $quote->shipping_policy,
            'tax_profile' => $quote->tax_profile,
            'fingerprint' => $quote->fingerprint,
            'seller' => $this->seller(),
            'payment_methods' => $this->paymentMethods(),
        ], $extra);
    }

    public function seller(): array
    {
        return [
            'name' => tenant('store_name') ?? tenant('id'),
            'tenant_id' => tenant('id'),
            'domain' => tenant()->domains()->orderBy('id')->value('domain'),
        ];
    }

    /**
     * Allowed payment methods. Banking is only offered when a verified bank
     * connection exists; COD is always available for an eligible order.
     */
    public function paymentMethods(): array
    {
        $banking = app(BankHubService::class)->available();

        return [
            [
                'code' => 'cod',
                'label' => 'Thanh toán khi nhận hàng (COD)',
                'available' => true,
                'requires_positive_total' => false,
            ],
            [
                'code' => 'banking',
                'label' => 'Chuyển khoản ngân hàng (SePay)',
                'available' => $banking,
                'requires_positive_total' => true,
            ],
        ];
    }

    /**
     * Stable hash over every input that changes the money.
     */
    private function fingerprint(array $quote, ?string $couponCode): string
    {
        $lines = array_map(fn (array $line): array => [
            $line['variant_id'],
            $line['quantity'],
            $line['unit_price'],
            $line['line_total_dong'],
        ], $quote['lines']);
        sort($lines);

        return hash('sha256', json_encode([
            'v' => 1,
            'currency' => $quote['currency'],
            'lines' => $lines,
            'coupon' => $couponCode === null ? null : Str::upper(trim($couponCode)),
            'discount' => $quote['discount_dong'],
            'shipping' => [$quote['shipping_policy']['code'], $quote['shipping_dong']],
            'tax' => [$quote['tax_profile']['status'], $quote['tax_dong']],
            'subtotal' => $quote['subtotal_dong'],
            'grand_total' => $quote['grand_total_dong'],
        ], JSON_THROW_ON_ERROR));
    }
}
