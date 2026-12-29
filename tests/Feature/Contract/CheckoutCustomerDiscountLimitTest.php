<?php

namespace Tests\Feature\Contract;

use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Order;
use Tests\TenantApiTestCase;

class CheckoutCustomerDiscountLimitTest extends TenantApiTestCase
{
    private function contact(string $email, string $phone): array
    {
        return ['customer_email' => $email, 'customer_phone' => $phone];
    }

    public function test_public_coupon_remains_available_and_limited_coupon_requires_contact_only(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('100000.00', 10);
        $session = $this->makeCheckoutCart($variant);
        Discount::create(['code' => 'PUBLIC', 'type' => 'fixed', 'value' => 10000, 'show_at_checkout' => true]);
        Discount::create(['code' => 'LIMITED', 'type' => 'fixed', 'value' => 20000, 'show_at_checkout' => true, 'usage_limit_per_customer' => 1]);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])
            ->assertOk()->assertJsonPath('data.recommended_coupon.code', 'PUBLIC');
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session, 'coupon_code' => 'PUBLIC'])
            ->assertOk()->assertJsonPath('data.discount.code', 'PUBLIC');
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session, 'coupon_code' => 'LIMITED'])
            ->assertUnprocessable()->assertJsonPath('code', 'discount_contact_required');
        $contact = $this->contact('discount-guest@example.test', '0901234567');
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session] + $contact)
            ->assertOk()->assertJsonPath('data.recommended_coupon.code', 'LIMITED');
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session, 'coupon_code' => 'LIMITED'] + $contact)
            ->assertOk()->assertJsonPath('data.discount.code', 'LIMITED');
        $this->assertSame(0, DiscountRedemption::count());

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($session, [
            'coupon_code' => 'LIMITED', 'customer_email' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors('customer_email');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($session, ['coupon_code' => 'LIMITED'] + $contact))
            ->assertCreated();
        $this->assertSame(1, Order::count());
        $this->assertSame(1, DiscountRedemption::count());
    }

    public function test_matching_either_normalized_contact_counts_once_and_rechecks_at_order_time(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('100000.00', 10);
        $discount = Discount::create(['code' => 'LIMITED', 'type' => 'fixed', 'value' => 20000,
            'show_at_checkout' => true, 'usage_limit' => 4, 'usage_limit_per_customer' => 2]);
        $first = $this->makeCheckoutCart($variant);
        $second = $this->makeCheckoutCart($variant);
        $third = $this->makeCheckoutCart($variant);
        $a = $this->contact('discount-a@example.test', '0901234567');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($first, ['coupon_code' => 'LIMITED'] + $a))
            ->assertCreated();

        // Both contact fields match one ledger entry, so a two-use limit still has one available use.
        $secondQuote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $second, 'coupon_code' => 'LIMITED',
        ] + $a)->assertOk()->json('data.token');
        $thirdQuote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $third, 'coupon_code' => 'LIMITED',
        ] + $a)->assertOk()->json('data.token');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($second, [
            'coupon_code' => 'LIMITED', 'quote_token' => $secondQuote,
        ] + $a))->assertCreated();
        $byEmail = $this->contact('DISCOUNT-A@example.test', '0908888888');
        $byPhone = $this->contact('discount-other@example.test', '+84 901 234 567');
        foreach ([$byEmail, $byPhone] as $contact) {
            $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
                'session_id' => $third, 'coupon_code' => 'LIMITED',
            ] + $contact)->assertUnprocessable()->assertJsonPath('code', 'discount_customer_limit_reached');
        }
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($third, [
            'coupon_code' => 'LIMITED', 'quote_token' => $thirdQuote,
        ] + $a))->assertUnprocessable()->assertJsonPath('code', 'discount_customer_limit_reached');
        $this->assertSame(2, DiscountRedemption::where('discount_id', $discount->id)->count());

        $differentContact = $this->contact('discount-b@example.test', '0909876543');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($third, [
            'coupon_code' => 'LIMITED',
        ] + $differentContact))->assertCreated();
        $this->assertSame(3, DiscountRedemption::where('discount_id', $discount->id)->count());
    }

    public function test_authenticated_customer_account_history_remains_counted(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$account, $customer] = $this->createCustomerAccountFixture('discount-account@example.test');
        Discount::create(['code' => 'LIMITED', 'type' => 'fixed', 'value' => 10000, 'usage_limit_per_customer' => 1]);
        $variant = $this->makeCheckoutVariant('100000.00', 5);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$account->createToken('test-customer-session', ['customer', 'tenant:'.$tenant->id])->plainTextToken);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($this->makeCheckoutCart($variant), [
            'coupon_code' => 'LIMITED',
        ] + $this->contact($account->email, '0901234567')))->assertCreated();
        $this->assertSame($customer->id, Order::firstOrFail()->customer_id);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $this->makeCheckoutCart($variant), 'coupon_code' => 'LIMITED',
        ] + $this->contact('another-contact@example.test', '0903333333'))
            ->assertUnprocessable()->assertJsonPath('code', 'discount_customer_limit_reached');
    }
}
