<?php

namespace Tests\Feature\Contract;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

/**
 * Exact VND arithmetic at the HTTP boundary, including the fixtures written in
 * docs/requirements/ke-hoach-nghiep-vu-p0-p2.md.
 */
class CheckoutQuoteContractTest extends TenantApiTestCase
{
    public function test_quote_returns_whole_dong_totals_and_ignores_client_prices(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(price: '175.00', stock: 10);
        $sessionId = $this->makeCart($variant, 2);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
            // Client-supplied money must never reach the totals.
            'price' => 0.01,
            'unit_price' => 0.01,
            'total' => 0.02,
            'grand_total' => 0.02,
        ])->assertOk();

        // F1: 175.00 x 2 = 350 đồng exactly.
        $response->assertJsonPath('data.subtotal_dong', 350);
        $response->assertJsonPath('data.grand_total_dong', 350);
        $response->assertJsonPath('data.shipping_dong', 0);
        $response->assertJsonPath('data.tax_dong', 0);
        $response->assertJsonPath('data.subtotal', '350.00');
        $response->assertJsonPath('data.grand_total', '350.00');
        $response->assertJsonPath('data.lines.0.unit_price_dong', 175);
        $response->assertJsonPath('data.lines.0.line_total_dong', 350);
        $response->assertJsonPath('data.lines.0.quantity', 2);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $response->json('data.token'));
    }

    public function test_quote_exposes_seller_shipping_policy_tax_gate_and_payment_methods(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(price: '100.00', stock: 5);
        $sessionId = $this->makeCart($variant, 1);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk();

        $response->assertJsonPath('data.shipping_policy.code', 'flat_free');
        $response->assertJsonPath('data.shipping_policy.amount_dong', 0);
        // No approved tax profile: unconfigured, never "exempt".
        $response->assertJsonPath('data.tax_profile.status', 'unconfigured');
        $response->assertJsonPath('data.tax_profile.determined', false);
        $this->assertNull($response->json('data.tax_profile.rate_basis_points'));
        $this->assertNotEmpty($response->json('data.seller.name'));
        $this->assertSame('cod', $response->json('data.payment_methods.0.code'));
    }

    public function test_seller_domain_prefers_current_root_subdomain_over_old_domain(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.central_domains' => ['tenantify.id.vn', 'platform.localhost', '127.0.0.1'],
        ]);

        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $tenant->domains()->create(['domain' => 'preferred-quote.tenantify.id.vn']);
        $variant = $this->makeVariant(price: '10.00', stock: 2);
        $sessionId = $this->makeCart($variant, 1);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $sessionId])
            ->assertOk()
            ->assertJsonPath('data.seller.domain', 'preferred-quote.tenantify.id.vn');
    }

    public function test_two_fractional_cents_lines_allocate_without_losing_a_dong(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        // F2: two lines at 33.33 -> 67 đồng, allocated 34 + 33.
        $first = $this->makeVariant(price: '33.33', stock: 5, sku: 'F2-A');
        $second = $this->makeVariant(price: '33.33', stock: 5, sku: 'F2-B');
        $sessionId = $this->makeCartWith([$first, $second]);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk();

        $response->assertJsonPath('data.subtotal_dong', 67);
        $lines = collect($response->json('data.lines'))->pluck('line_total_dong')->all();
        $this->assertSame(67, array_sum($lines));
        $this->assertSame([34, 33], $lines);
        // Stored hundredths are preserved honestly as a flag.
        $this->assertTrue($response->json('data.lines.0.legacy_fraction_present'));
        $this->assertSame('33.33', $response->json('data.lines.0.unit_price'));
    }

    public function test_three_fractional_lines_use_largest_remainder(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        // F6: 10.50, 10.50, 10.20 -> 31 đồng allocated 11, 10, 10.
        $sessionId = $this->makeCartWith([
            $this->makeVariant(price: '10.50', stock: 5, sku: 'F6-A'),
            $this->makeVariant(price: '10.50', stock: 5, sku: 'F6-B'),
            $this->makeVariant(price: '10.20', stock: 5, sku: 'F6-C'),
        ]);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk();

        $response->assertJsonPath('data.subtotal_dong', 31);
        $this->assertSame([11, 10, 10], collect($response->json('data.lines'))->pluck('line_total_dong')->all());
    }

    public function test_quote_rejects_inactive_variants_and_short_stock(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(price: '50.00', stock: 1);
        $sessionId = $this->makeCart($variant, 3);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertStatus(422)->assertJsonPath('code', 'line_insufficient_stock');

        $variant->update(['is_active' => false]);

        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertStatus(422)->assertJsonPath('code', 'line_ineligible');
    }

    public function test_quote_token_is_bound_to_the_cart_session(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(price: '20.00', stock: 5);
        $sessionId = $this->makeCart($variant, 1);

        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $sessionId,
        ])->assertOk()->json('data.token');

        // Another session with the same token must not be able to place an order.
        $otherVariant = $this->makeVariant(price: '20.00', stock: 5, sku: 'OTHER-'.uniqid());
        $otherSession = $this->makeCart($otherVariant, 1);

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_merge(
            $this->checkoutPayload($otherSession),
            ['quote_token' => $token],
        ), ['Idempotency-Key' => 'iso-'.uniqid()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'quote_expired');
    }

    private function makeVariant(string $price, int $stock, ?string $sku = null): ProductVariant
    {
        $product = Product::create([
            'name' => 'Quote product '.uniqid(),
            'slug' => 'quote-'.uniqid(),
            'base_price' => $price,
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => $sku ?? 'SKU-'.uniqid(),
            'price' => $price,
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeCart(ProductVariant $variant, int $quantity): string
    {
        return $this->makeCartWith([$variant], $quantity);
    }

    /**
     * @param  array<int, ProductVariant>  $variants
     */
    private function makeCartWith(array $variants, int $quantity = 1): string
    {
        $sessionId = 'quote-session-'.uniqid();
        $cart = Cart::create(['session_id' => $sessionId]);

        foreach ($variants as $variant) {
            CartItem::create([
                'cart_id' => $cart->id,
                'variant_id' => $variant->id,
                'quantity' => $quantity,
            ]);
        }

        return $sessionId;
    }

    private function checkoutPayload(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'customer_name' => 'Quote Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => null,
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'HCM'],
            'payment_method' => 'cod',
        ];
    }
}
