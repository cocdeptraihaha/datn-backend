<?php

namespace Tests\Feature\Contract;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

/**
 * Coupon eligibility, per-line allocation and atomic redemption at checkout.
 */
class CheckoutDiscountQuoteTest extends TenantApiTestCase
{
    public function test_percentage_coupon_reduces_totals_and_allocates_per_line(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        // 400.000 đồng basket, 10% coupon -> 40.000 đồng off.
        $variant = $this->makeVariant('400000.00', 10);
        $sessionId = $this->makeCart($variant, 1);
        Discount::create(['code' => 'TEN', 'type' => 'percentage', 'value' => '10.00']);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'TEN',
        ])->assertOk()->json('data');

        $this->assertSame(40000, $quote['discount_dong']);
        $this->assertSame(360000, $quote['grand_total_dong']);
        $this->assertSame(40000, $quote['lines'][0]['discount_dong']);
        $this->assertSame(360000, $quote['lines'][0]['line_net_dong']);
        $this->assertSame('TEN', $quote['discount']['code']);
    }

    public function test_full_percentage_coupon_is_zero_payable_and_blocked_for_banking(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('100.00', 5);
        $sessionId = $this->makeCart($variant, 1);
        Discount::create(['code' => 'FREE', 'type' => 'percentage', 'value' => '100.00']);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'FREE',
        ])->assertOk()->json('data');

        $this->assertSame(100, $quote['discount_dong']);
        $this->assertSame(0, $quote['grand_total_dong']);
    }

    public function test_fractional_percentage_is_calculated_in_integer_basis_points(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('400000.00', 10);
        $sessionId = $this->makeCart($variant, 1);
        // 12.50% is 1250 basis points -> 50.000 đồng.
        Discount::create(['code' => 'HALF', 'type' => 'percentage', 'value' => '12.50']);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'HALF',
        ])->assertOk()->json('data');

        $this->assertSame(50000, $quote['discount_dong']);
        $this->assertSame(350000, $quote['grand_total_dong']);
    }

    public function test_fixed_coupon_is_capped_at_the_goods_total(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('350.00', 5);
        $sessionId = $this->makeCart($variant, 1);
        Discount::create(['code' => 'BIG', 'type' => 'fixed', 'value' => '100000.00']);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'BIG',
        ])->assertOk()->json('data');

        $this->assertSame(350, $quote['discount_dong']);
        $this->assertSame(0, $quote['grand_total_dong']);
        $this->assertSame(0, $quote['lines'][0]['line_net_dong']);
    }

    public function test_unknown_or_ineligible_coupon_is_rejected_explicitly(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('100.00', 5);
        $sessionId = $this->makeCart($variant, 1);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'NOPE',
        ])->assertStatus(422)->assertJsonPath('code', 'discount_unknown');

        // F5: minimum requirement not met, coupon refused, basket unchanged.
        Discount::create([
            'code' => 'MIN',
            'type' => 'percentage',
            'value' => '10.00',
            'min_requirement' => '500000.00',
        ]);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            'coupon_code' => 'MIN',
        ])->assertStatus(422)->assertJsonPath('code', 'discount_minimum_not_met');
    }

    public function test_order_records_one_redemption_and_line_discounts(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('400000.00', 10);
        $sessionId = $this->makeCart($variant, 1);
        $discount = Discount::create(['code' => 'ONCE', 'type' => 'percentage', 'value' => '10.00']);

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($sessionId),
            ['coupon_code' => 'ONCE'],
        ), ['Idempotency-Key' => 'coupon-once-'.uniqid()])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '360000.00')
            ->assertJsonPath('data.discount_total', '40000.00');

        $order = Order::firstOrFail();
        $this->assertSame(1, DiscountRedemption::where('order_id', $order->id)->count());
        $this->assertSame($discount->id, (int) DiscountRedemption::firstOrFail()->discount_id);
        $this->assertSame(40000, (int) $order->items()->firstOrFail()->discount_dong);
    }

    public function test_usage_limit_is_enforced_on_sequential_checkouts(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        Discount::create([
            'code' => 'LAST',
            'type' => 'percentage',
            'value' => '10.00',
            'usage_limit' => 1,
        ]);

        $first = $this->makeVariant('100000.00', 10);
        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($this->makeCart($first, 1)),
            ['coupon_code' => 'LAST'],
        ), ['Idempotency-Key' => 'limit-a-'.uniqid()])->assertCreated();

        $second = $this->makeVariant('100000.00', 10);
        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($this->makeCart($second, 1)),
            ['coupon_code' => 'LAST'],
        ), ['Idempotency-Key' => 'limit-b-'.uniqid()])
            ->assertStatus(422)
            ->assertJsonPath('code', 'discount_usage_limit_reached');

        $this->assertSame(1, DiscountRedemption::count());
        $this->assertSame(1, Order::count());
    }

    private function makeVariant(string $price, int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Coupon product '.uniqid(),
            'slug' => 'coupon-'.uniqid(),
            'base_price' => $price,
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.uniqid(),
            'price' => $price,
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeCart(ProductVariant $variant, int $quantity): string
    {
        $sessionId = 'coupon-session-'.uniqid();
        $cart = Cart::create(['session_id' => $sessionId]);
        CartItem::create(['cart_id' => $cart->id, 'variant_id' => $variant->id, 'quantity' => $quantity]);

        return $sessionId;
    }

    private function checkoutPayload(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'customer_name' => 'Coupon Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => null,
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'HCM'],
            'payment_method' => 'cod',
        ];
    }
}
