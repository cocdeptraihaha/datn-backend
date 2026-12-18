<?php

namespace Tests\Feature\Contract;

use App\Models\Order;
use Tests\TenantApiTestCase;

class CheckoutQuoteStaleTest extends TenantApiTestCase
{
    public function test_repriced_quote_returns_409_with_a_token_that_can_then_confirm(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('175.00', 10);
        $sessionId = $this->makeCheckoutCart($variant, 2);
        $payload = $this->makeCheckoutPayload($sessionId);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data');

        $this->assertSame(350, $quote['grand_total_dong']);

        $variant->update(['price' => '200.00']);

        $stale = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => $quote['token'],
        ]), ['Idempotency-Key' => 'stale-'.uniqid()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'quote_stale');

        // The replacement quote must be real, committed and priced at 400 đồng.
        $freshToken = (string) $stale->json('data.token');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $freshToken);
        $this->assertSame(400, $stale->json('data.grand_total_dong'));
        $this->assertSame(0, Order::count(), 'A stale attempt must not create an order.');
        $this->assertSame(10, $variant->fresh()->stock_quantity, 'A stale attempt must not move stock.');

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => $freshToken,
        ]), ['Idempotency-Key' => 'stale-confirm-'.uniqid()])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '400.00')
            ->assertJsonPath('data.items.0.price', '200.00');

        $this->assertSame(1, Order::count());
        $this->assertSame(8, $variant->fresh()->stock_quantity);
    }

    public function test_unchanged_quote_places_the_order_normally(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('175.00', 10);
        $sessionId = $this->makeCheckoutCart($variant, 2);

        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data.token');

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->makeCheckoutPayload($sessionId),
            ['quote_token' => $token],
        ), ['Idempotency-Key' => 'current-'.uniqid()])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '350.00');
    }

    public function test_same_key_with_a_different_buyer_in_the_same_session_is_rejected(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('100.00', 10);
        $sessionId = $this->makeCheckoutCart($variant, 1);
        $key = ['Idempotency-Key' => 'conflict-'.uniqid()];

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), $key)
            ->assertCreated();

        $rebuilt = $this->makeCheckoutVariant('100.00', 10);
        $this->makeCheckoutCart($rebuilt, 1, $sessionId);

        $otherPayload = $this->makeCheckoutPayload($sessionId, ['customer_name' => 'Different Buyer']);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $otherPayload, $key)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_key_conflict');

        $this->assertSame(1, Order::count());
        $this->assertSame(10, $rebuilt->fresh()->stock_quantity);
    }

    public function test_repriced_confirmation_requires_a_new_key_and_never_rebinds_a_placed_order(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('100.00', 10);
        $sessionId = $this->makeCheckoutCart($variant, 1);
        $payload = $this->makeCheckoutPayload($sessionId);
        $oldKey = ['Idempotency-Key' => 'reprice-old-'.uniqid()];

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data');

        $variant->update(['price' => '150.00']);

        $stale = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => $quote['token'],
        ]), $oldKey)->assertStatus(409)->assertJsonPath('code', 'quote_stale');

        // Reusing the OLD key cannot rebind to the repriced quote.
        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => (string) $stale->json('data.token'),
        ]), $oldKey)
            ->assertStatus(409)
            ->assertJsonPath('code', 'submission_in_progress');

        $this->assertSame(0, Order::count());

        $freshKey = ['Idempotency-Key' => 'reprice-new-'.uniqid()];
        $confirmed = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => (string) $stale->json('data.token'),
        ]), $freshKey)
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '150.00');

        $replay = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => (string) $stale->json('data.token'),
        ]), $freshKey)->assertCreated();

        $this->assertSame($confirmed->json('data.order_number'), $replay->json('data.order_number'));
        $this->assertSame(1, Order::count());
    }

    public function test_expired_token_is_rejected_without_creating_an_order(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant('100.00', 10);
        $sessionId = $this->makeCheckoutCart($variant, 1);

        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data.token');

        $this->travel(31)->minutes();

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->makeCheckoutPayload($sessionId),
            ['quote_token' => $token],
        ), ['Idempotency-Key' => 'expired-'.uniqid()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'quote_expired');

        $this->assertSame(0, Order::count());
    }
}
