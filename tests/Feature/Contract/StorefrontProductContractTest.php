<?php

namespace Tests\Feature\Contract;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class StorefrontProductContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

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

    public function test_index_can_be_filtered_by_category_slug(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Áo', 'slug' => 'ao-filter']);
        Product::create([
            'name' => 'Trong nhóm',
            'slug' => 'sp-in-'.uniqid(),
            'category_id' => $category->id,
            'base_price' => 100000,
            'is_active' => true,
        ]);
        $this->makeProduct('Ngoài nhóm');

        $this->getJson($this->tenantUrl($domain, 'products?category_slug=ao-filter'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Trong nhóm');
    }

    public function test_index_search_matches_case_insensitively_and_keeps_raw_wildcards(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->makeProduct('Cotton Polo');
        $this->makeProduct('Linen Shirt');

        $this->getJson($this->tenantUrl($domain, 'products?search=COTTON'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Cotton Polo');

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('Cot%')))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Cotton Polo');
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
        // decimal:2 vẫn là chuỗi.
        $response->assertJsonPath('data.variants.0.price', '150000.00');
    }

    public function test_show_is_cached_as_a_plain_array_and_invalidated_on_write(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo phông', 100000);

        // Prime the cache.
        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))
            ->assertOk()
            ->assertJsonPath('data.base_price', '100000.00');

        // Write through the admin endpoint -> StorefrontCache version bump.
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

    private function makeProduct(string $name, float $price = 100000, bool $active = true): Product
    {
        return Product::create([
            'name' => $name,
            'slug' => 'sp-'.uniqid(),
            'base_price' => $price,
            'is_active' => $active,
        ]);
    }
}
