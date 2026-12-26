<?php

namespace Tests\Feature\Contract;

use App\Models\CartItem;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Order;
use Tests\TenantApiTestCase;

class CheckoutCouponSuggestionTest extends TenantApiTestCase
{
    private function coupon(string $code, array $overrides = []): Discount
    {
        return Discount::create(array_merge([
            'code' => $code, 'type' => 'fixed', 'value' => 60, 'show_at_checkout' => true,
        ], $overrides));
    }

    public function test_best_depends_on_the_current_cart_and_never_applies_or_reserves_itself(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        $variant = $this->makeCheckoutVariant('100.00', 8);
        $session = $this->makeCheckoutCart($variant, 1);
        $url = $this->tenantUrl($domain, 'checkout/quote');
        $this->coupon('FIXED');
        $this->coupon('HALF', ['type' => 'percentage', 'value' => 50]);
        $this->coupon('VIP', ['show_at_checkout' => false, 'value' => 1000]);

        $base = $this->postJson($url, ['session_id' => $session])->assertOk();
        $base->assertJsonPath('data.recommended_coupon', ['code' => 'FIXED', 'amount_dong' => 60])
            ->assertJsonPath('data.discount_dong', 0)->assertJsonPath('data.grand_total_dong', 100);
        $this->assertStringNotContainsString('VIP', $base->getContent());
        CartItem::query()->firstOrFail()->update(['quantity' => 3]);
        $this->postJson($url, ['session_id' => $session])->assertOk()
            ->assertJsonPath('data.recommended_coupon', ['code' => 'HALF', 'amount_dong' => 150]);
        $this->postJson($url, ['session_id' => $session, 'coupon_code' => 'FIXED'])->assertOk()
            ->assertJsonPath('data.discount.code', 'FIXED')
            ->assertJsonPath('data.recommended_coupon.code', 'HALF');
        $this->postJson($url, ['session_id' => $session, 'coupon_code' => 'HALF'])->assertOk()
            ->assertJsonPath('data.discount_dong', 150)->assertJsonPath('data.recommended_coupon', null);
        $this->postJson($url, ['session_id' => $session, 'coupon_code' => 'VIP'])->assertOk()
            ->assertJsonPath('data.grand_total_dong', 0)->assertJsonPath('data.recommended_coupon', null);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, DiscountRedemption::count());
        $this->assertEquals(8, $variant->fresh()->stock_quantity);
    }

    public function test_only_effective_codes_are_returned_and_redemption_is_rechecked_on_apply(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        $variant = $this->makeCheckoutVariant('100.00', 8);
        $session = $this->makeCheckoutCart($variant, 1);
        $url = $this->tenantUrl($domain, 'checkout/quote');
        $this->coupon('FUTURE', ['start_date' => now()->addDay()]);
        $this->coupon('EXPIRED', ['end_date' => now()->subDay()]);
        $this->coupon('HIGH-MIN', ['min_requirement' => 101]);
        $this->coupon('ZERO', ['value' => 0]);
        $this->coupon('INVALID', ['type' => 'percentage', 'value' => 101]);
        $this->coupon('DELETED')->delete();
        $this->coupon(str_repeat('Q', 65));
        $this->postJson($url, ['session_id' => $session])->assertOk()->assertJsonPath('data.recommended_coupon', null);

        $last = $this->coupon('LAST', ['usage_limit' => 1]);
        $this->postJson($url, ['session_id' => $session])->assertOk()->assertJsonPath('data.recommended_coupon.code', 'LAST');
        // Synthetic prior redemption, not a checkout or provider call.
        $order = Order::create([
            'order_number' => 'FIXTURE-PAST', 'customer_name' => 'Fixture', 'customer_phone' => '0900000000',
            'status' => 'open', 'financial_status' => 'pending', 'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod', 'subtotal' => 100, 'discount_total' => 60, 'shipping_total' => 0,
            'grand_total' => 40, 'shipping_address' => ['city' => 'Fixture'],
        ]);
        DiscountRedemption::create([
            'discount_id' => $last->id, 'order_id' => $order->id, 'code' => 'LAST', 'type' => 'fixed',
            'value' => 60, 'amount_dong' => 60,
        ]);
        $this->postJson($url, ['session_id' => $session, 'coupon_code' => 'LAST'])
            ->assertUnprocessable()->assertJsonPath('code', 'discount_usage_limit_reached');
        $this->postJson($url, ['session_id' => $session])->assertOk()->assertJsonPath('data.recommended_coupon', null);
        $this->assertSame(1, DiscountRedemption::count());
    }

    public function test_visibility_defaults_off_and_is_reversible_via_authorized_merchant_endpoint(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        $session = $this->makeCheckoutCart($this->makeCheckoutVariant('100.00', 2), 1);
        $quote = fn () => $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])->assertOk();
        $create = $this->postJson($this->adminUrl('admin/discounts'), ['code' => 'SHOP', 'type' => 'fixed', 'value' => 500])
            ->assertCreated()->assertJsonPath('data.show_at_checkout', false);
        $url = $this->adminUrl('admin/discounts/'.$create->json('data.id'));
        $quote()->assertJsonPath('data.recommended_coupon', null);
        $this->putJson($url, ['show_at_checkout' => true])->assertOk();
        $this->coupon('TIED', ['value' => 1000]);
        $quote()->assertJsonPath('data.recommended_coupon', ['code' => 'SHOP', 'amount_dong' => 100]);
        $this->putJson($url, ['show_at_checkout' => false])->assertOk();
        $quote()->assertJsonPath('data.recommended_coupon.code', 'TIED');
    }
}
