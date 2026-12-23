<?php

namespace Tests\Feature\Contract;

use App\Models\ProductVariant;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\CreatesProductFixtures;
use Tests\TenantApiTestCase;

class StorefrontProductContractTest extends TenantApiTestCase
{
    use AssertsJsonShape, CreatesProductFixtures;

    public function test_index_puts_tenant_in_meta_and_products_in_data(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $this->makeProduct('Áo phông');

        $response = $this->getJson($this->tenantUrl($domain, 'products'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'tenant', 'tenant_id']);
        $response->assertJsonPath('meta.tenant', $tenant->id);
        $response->assertJsonPath('meta.tenant_id', $tenant->id);
        $response->assertJsonPath('data.0.name', 'Áo phông');
        $this->assertArrayHasKey('variants', $response->json('data.0'));
        $this->assertArrayHasKey('thumbnail', $response->json('data.0'));
    }

    public function test_show_puts_the_tenant_in_meta_and_the_product_in_data(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo phông', 150000);
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'AO-1',
            'price' => 150000,
            'stock_quantity' => 3,
            'is_active' => true,
        ]);

        $response = $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))->assertOk();

        $this->assertEnvelope($response, ['tenant']);
        $response->assertJsonPath('meta.tenant', $tenant->id);
        $response->assertJsonPath('data.slug', $product->slug);
        $response->assertJsonPath('data.variants.0.sku', 'AO-1');
        $response->assertJsonPath('data.variants.0.price', '150000.00');
    }

    public function test_show_is_cached_as_a_plain_array_and_invalidated_on_write(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo phông', 100000);

        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))
            ->assertOk()
            ->assertJsonPath('data.base_price', '100000.00');

        $this->putJson($this->adminUrl('admin/products/'.$product->id), [
            'base_price' => 175000,
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))
            ->assertOk()
            ->assertJsonPath('data.base_price', '175000.00');
    }

    public function test_inactive_products_are_not_exposed(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->makeProduct('Ẩn', 100000, false);

        $this->getJson($this->tenantUrl($domain, 'products'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
