<?php

namespace Tests\Feature\Contract;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

/**
 * Quote staleness and submission identity.
 *
 * The regression these lock in: a stale quote must hand back a replacement
 * token that actually works. If the replacement were written inside the same
 * transaction that then aborts, the customer would be stuck in a loop.
 */
class CheckoutQuoteStaleTest extends TenantApiTestCase
{
    public function test_repriced_quote_returns_409_with_a_token_that_can_then_confirm(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('175.00', 10);
        $sessionId = $this->makeCart($variant, 2);
        $payload = $this->checkoutPayload($sessionId);

        $quote = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data');

        $this->assertSame(350, $quote['grand_total_dong']);

        // Price changes after the customer saw the quote.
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

        // Confirming the replacement with a new key succeeds at the new price.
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
        $variant = $this->makeVariant('175.00', 10);
        $sessionId = $this->makeCart($variant, 2);

        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data.token');

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($sessionId),
            ['quote_token' => $token],
        ), ['Idempotency-Key' => 'current-'.uniqid()])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '350.00');
    }

    public function test_retry_of_the_same_submission_replays_the_same_order(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('175.00', 10);
        $sessionId = $this->makeCart($variant, 2);
        $payload = $this->checkoutPayload($sessionId);
        $key = ['Idempotency-Key' => 'replay-'.uniqid()];

        $first = $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $key)->assertCreated();
        $second = $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $key)->assertCreated();

        $this->assertSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertSame(1, Order::count());
        $this->assertSame(8, $variant->fresh()->stock_quantity, 'Replay must not deduct stock twice.');
    }

    public function test_same_key_with_a_different_buyer_in_the_same_session_is_rejected(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('100.00', 10);
        $sessionId = $this->makeCart($variant, 1);
        $key = ['Idempotency-Key' => 'conflict-'.uniqid()];

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload($sessionId), $key)
            ->assertCreated();

        // Re-arm the same cart session (the successful order cleared it) and try
        // to spend the same key for a different buyer. This must be refused, not
        // turned into a second order.
        $rebuilt = $this->makeVariant('100.00', 10);
        $this->makeCartInSession($rebuilt, 1, $sessionId);

        $otherPayload = $this->checkoutPayload($sessionId);
        $otherPayload['customer_name'] = 'Different Buyer';

        $this->postJson($this->tenantUrl($domain, 'checkout'), $otherPayload, $key)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_key_conflict');

        $this->assertSame(1, Order::count());
        $this->assertSame(10, $rebuilt->fresh()->stock_quantity);
    }

    public function test_distinct_sessions_sharing_a_key_still_get_their_own_orders(): void
    {
        // Preserves the documented guest behaviour: the submission scope is
        // tenant + actor + cart session + key, so two different shoppers who
        // happen to use the same key never collide.
        [, , $domain] = $this->actingAsTenantRole('owner');
        $key = ['Idempotency-Key' => 'shared-guest-'.uniqid()];

        $firstSession = $this->makeCart($this->makeVariant('100.00', 10), 1);
        $secondSession = $this->makeCart($this->makeVariant('100.00', 10), 1);

        $first = $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload($firstSession), $key)
            ->assertCreated();
        $second = $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload($secondSession), $key)
            ->assertCreated();

        $this->assertNotSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertSame(2, Order::count());
    }

    public function test_repriced_confirmation_requires_a_new_key_and_never_rebinds_a_placed_order(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('100.00', 10);
        $sessionId = $this->makeCart($variant, 1);
        $payload = $this->checkoutPayload($sessionId);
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

        // Explicit re-confirmation uses a FRESH key and succeeds at the new price.
        $freshKey = ['Idempotency-Key' => 'reprice-new-'.uniqid()];
        $confirmed = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => (string) $stale->json('data.token'),
        ]), $freshKey)
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '150.00');

        // Replaying the fresh key returns the exact same order.
        $replay = $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge($payload, [
            'quote_token' => (string) $stale->json('data.token'),
        ]), $freshKey)->assertCreated();

        $this->assertSame($confirmed->json('data.order_number'), $replay->json('data.order_number'));
        $this->assertSame(1, Order::count());
    }

    public function test_expired_token_is_rejected_without_creating_an_order(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant('100.00', 10);
        $sessionId = $this->makeCart($variant, 1);

        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data.token');

        $this->travel(31)->minutes();

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($sessionId),
            ['quote_token' => $token],
        ), ['Idempotency-Key' => 'expired-'.uniqid()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'quote_expired');

        $this->assertSame(0, Order::count());
    }

    private function makeVariant(string $price, int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Stale product '.uniqid(),
            'slug' => 'stale-'.uniqid(),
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
        return $this->makeCartInSession($variant, $quantity, 'stale-session-'.uniqid());
    }

    private function makeCartInSession(ProductVariant $variant, int $quantity, string $sessionId): string
    {
        $cart = Cart::create(['session_id' => $sessionId]);
        CartItem::create(['cart_id' => $cart->id, 'variant_id' => $variant->id, 'quantity' => $quantity]);

        return $sessionId;
    }

    private function checkoutPayload(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'customer_name' => 'Stale Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => null,
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'HCM'],
            'payment_method' => 'cod',
        ];
    }
}
