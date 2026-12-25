<?php

namespace Tests\Feature\Contract;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_parent_collection_includes_descendants_once_with_consistent_pagination_and_search(): void
    {
        config(['semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false]);
        [, , $domain] = $this->actingAsTenantRole('owner');

        $parent = Category::create(['name' => 'Dresses', 'slug' => 'dresses']);
        $child = Category::create(['name' => 'Day dresses', 'slug' => 'day-dresses', 'parent_id' => $parent->id]);
        $grandchild = Category::create(['name' => 'Summer dresses', 'slug' => 'summer-dresses', 'parent_id' => $child->id]);
        $outside = Category::create(['name' => 'Tops', 'slug' => 'tops']);
        foreach ([
            [$parent, 'Dress parent', 100, true],
            [$child, 'Dress child', 200, true],
            [$grandchild, 'Dress grandchild', 300, true],
            [$grandchild, 'Dress inactive', 150, false],
            [$outside, 'Dress outside', 125, true],
        ] as [$category, $name, $price, $active]) {
            $product = Product::create([
                'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name),
                'base_price' => $price, 'is_active' => $active,
            ]);
            if ($name === 'Dress grandchild') {
                foreach (['DRESS-A', 'DRESS-B'] as $sku) {
                    ProductVariant::create([
                        'product_id' => $product->id, 'sku' => $sku, 'price' => $price,
                        'stock_quantity' => 1, 'is_active' => true,
                    ]);
                }
            }
        }

        $parentUrl = $this->tenantUrl($domain, 'products?category_slug=dresses&sort=price_asc&per_page=2');
        $this->getJson($parentUrl.'&page=1')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.name', 'Dress parent')->assertJsonPath('data.1.name', 'Dress child')
            ->assertJsonCount(2, 'data');
        $this->getJson($parentUrl.'&page=2')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.name', 'Dress grandchild')->assertJsonCount(1, 'data');

        $this->getJson($this->tenantUrl($domain, 'products?category_id='.$parent->id.'&sort=price_asc'))
            ->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.2.name', 'Dress grandchild');
        $this->getJson($this->tenantUrl($domain, 'products?category_slug=day-dresses&sort=price_asc'))
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.name', 'Dress child')->assertJsonPath('data.1.name', 'Dress grandchild');
        $this->getJson($this->tenantUrl($domain, 'products?category_slug=summer-dresses'))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Dress grandchild');
        $searchUrl = $this->tenantUrl($domain, 'products?category_slug=dresses&search=dress&sort=price_asc');
        $this->getJson($searchUrl)->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonCount(3, 'data')->assertJsonPath('data.2.name', 'Dress grandchild');

        // Changing the hierarchy must invalidate cached browse and search results, not wait for TTL.
        $this->putJson($this->adminUrl('admin/categories/'.$grandchild->id), ['parent_id' => $outside->id])
            ->assertOk();
        $this->getJson($parentUrl.'&page=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($searchUrl)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->tenantUrl($domain, 'products?category_slug=tops&sort=price_asc'))
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.1.name', 'Dress grandchild');
    }

    public function test_parent_collection_terminates_on_a_corrupt_category_cycle_without_duplicates(): void
    {
        config(['semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false]);
        [, , $domain] = $this->actingAsTenantRole('owner');
        $a = Category::create(['name' => 'Cycle A', 'slug' => 'cycle-a']);
        $b = Category::create(['name' => 'Cycle B', 'slug' => 'cycle-b', 'parent_id' => $a->id]);
        // Simulate malformed legacy data bypassing request validation.
        DB::table('categories')->where('id', $a->id)->update(['parent_id' => $b->id]);
        foreach ([[$a, 'Product A', 100], [$b, 'Product B', 200]] as [$category, $name, $price]) {
            Product::create([
                'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name),
                'base_price' => $price, 'is_active' => true,
            ]);
        }

        $this->getJson($this->tenantUrl($domain, 'products?category_slug=cycle-a&sort=price_asc'))
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Product A')->assertJsonPath('data.1.name', 'Product B');
    }
}
