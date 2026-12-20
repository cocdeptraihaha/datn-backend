<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Media;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

class CatalogApiTest extends TenantApiTestCase
{
    public function test_only_root_categories_accept_a_cover_image(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $media = Media::create([
            'disk' => 'r2',
            'path' => 'tenants/1/categories/phone.webp',
            'url' => 'https://cdn.test/phone.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 1000,
            'alt_text' => 'Điện thoại',
        ]);

        $root = $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Điện thoại',
            'media_id' => $media->id,
        ])->assertCreated()
            ->assertJsonPath('data.media.url', $media->url)
            ->json('data');

        $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Phụ kiện',
            'parent_id' => $root['id'],
            'media_id' => $media->id,
        ])->assertUnprocessable();

        $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Phụ kiện',
            'parent_id' => $root['id'],
        ])->assertCreated();

        $this->getJson($this->tenantUrl($domain, 'categories'))
            ->assertOk()
            ->assertJsonFragment(['url' => $media->url]);
    }

    public function test_product_validation_rejects_missing_name_and_negative_price(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/products'), [
            'base_price' => -1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'base_price']);
    }

    public function test_admin_update_persists_variant_prices_and_refreshes_storefront_cache(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $product = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Áo phông nam',
            'base_price' => 0,
            'variants' => [
                ['sku' => 'AO-PHO-DEF', 'price' => 0, 'stock_quantity' => 99],
            ],
        ])->assertCreated()->json('data');

        $this->getJson($this->tenantUrl($domain, 'products/'.$product['id']))
            ->assertOk()
            ->assertJsonPath('data.variants.0.price', '0.00');

        $this->putJson($this->adminUrl('admin/products/'.$product['id']), [
            'name' => 'Áo phông nam',
            'base_price' => 100000,
            'variants' => [
                [
                    'id' => $product['variants'][0]['id'],
                    'sku' => 'AO-PHO-DEF',
                    'price' => 100000,
                    'stock_quantity' => 99,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.base_price', '100000.00')
            ->assertJsonPath('data.variants.0.price', '100000.00');

        $this->getJson($this->tenantUrl($domain, 'products/'.$product['id']))
            ->assertOk()
            ->assertJsonPath('data.variants.0.price', '100000.00');
    }

    public function test_simple_product_default_variant_follows_base_price_without_losing_stock(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $product = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Áo phông nam',
            'base_price' => 0,
            'variants' => [
                ['sku' => 'AO-PHO-DEF', 'price' => 0, 'stock_quantity' => 42],
            ],
        ])->assertCreated()->json('data');

        $this->putJson($this->adminUrl('admin/products/'.$product['id']), [
            'base_price' => 150000,
        ])->assertOk();

        $this->assertDatabaseHas('product_variants', [
            'id' => $product['variants'][0]['id'],
            'price' => 150000,
            'stock_quantity' => 42,
        ]);

        // The edit form sends one variant without an id for simple products:
        // only the price is synced, the generated SKU and stock are preserved.
        $this->putJson($this->adminUrl('admin/products/'.$product['id']), [
            'base_price' => 200000,
            'variants' => [
                ['sku' => 'AO-PHO-DEF', 'price' => 200000, 'stock_quantity' => 100],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('product_variants', [
            'id' => $product['variants'][0]['id'],
            'sku' => 'AO-PHO-DEF',
            'price' => 200000,
            'stock_quantity' => 42,
        ]);

        $this->getJson($this->tenantUrl($domain, 'products/'.$product['id']))
            ->assertOk()
            ->assertJsonPath('data.variants.0.price', '200000.00');
    }

    public function test_product_update_preserves_variant_attributes_when_omitted_and_clears_on_explicit_empty_list(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'select']);
        $red = AttributeValue::create([
            'attribute_id' => $color->id,
            'value' => 'Đỏ',
            'label' => 'Đỏ',
        ]);

        $product = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Áo màu',
            'base_price' => 100000,
            'variants' => [
                ['sku' => 'AO-DO', 'price' => 100000, 'stock_quantity' => 5, 'attribute_value_ids' => [$red->id]],
                ['sku' => 'AO-XANH', 'price' => 120000, 'stock_quantity' => 2, 'attribute_value_ids' => []],
            ],
        ])->assertCreated()->json('data');

        $variantId = $product['variants'][0]['id'];
        $secondVariantId = $product['variants'][1]['id'];

        $this->assertDatabaseHas('variant_attribute_values', [
            'variant_id' => $variantId,
            'attribute_value_id' => $red->id,
        ]);
        $this->assertSame(['color' => 'Đỏ'], ProductVariant::findOrFail($variantId)->options_summary);

        $this->putJson($this->adminUrl('admin/products/'.$product['id']), [
            'name' => 'Áo màu',
            'base_price' => 100000,
            'variants' => [
                ['id' => $variantId, 'sku' => 'AO-DO', 'price' => 100000, 'stock_quantity' => 5],
                ['id' => $secondVariantId, 'sku' => 'AO-XANH', 'price' => 120000, 'stock_quantity' => 2],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('variant_attribute_values', [
            'variant_id' => $variantId,
            'attribute_value_id' => $red->id,
        ]);
        $this->assertSame(['color' => 'Đỏ'], ProductVariant::findOrFail($variantId)->options_summary);

        $this->getJson($this->tenantUrl($domain, 'products/'.$product['id']))
            ->assertOk()
            ->assertJsonPath('data.variants.0.options_summary', ['color' => 'Đỏ'])
            ->assertJsonPath('data.variants.0.attribute_values.0.id', $red->id);

        $this->putJson($this->adminUrl('admin/products/'.$product['id']), [
            'name' => 'Áo màu',
            'base_price' => 100000,
            'variants' => [
                ['id' => $variantId, 'sku' => 'AO-DO', 'price' => 100000, 'stock_quantity' => 5, 'attribute_value_ids' => []],
                ['id' => $secondVariantId, 'sku' => 'AO-XANH', 'price' => 120000, 'stock_quantity' => 2],
            ],
        ])->assertOk();

        $this->assertDatabaseMissing('variant_attribute_values', ['variant_id' => $variantId]);
        $this->assertSame([], ProductVariant::findOrFail($variantId)->options_summary);
    }

    public function test_storefront_product_detail_returns_all_active_skus_without_attributes(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $product = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Sản phẩm ba SKU',
            'base_price' => 100000,
            'variants' => [
                ['sku' => 'SKU-A', 'price' => 100000, 'stock_quantity' => 3],
                ['sku' => 'SKU-B', 'price' => 120000, 'stock_quantity' => 4],
                ['sku' => 'SKU-C', 'price' => 140000, 'stock_quantity' => 5],
            ],
        ])->assertCreated()->json('data');

        $this->getJson($this->tenantUrl($domain, 'products/'.$product['id']))
            ->assertOk()
            ->assertJsonCount(3, 'data.variants')
            ->assertJsonPath('data.variants.0.sku', 'SKU-A')
            ->assertJsonPath('data.variants.1.sku', 'SKU-B')
            ->assertJsonPath('data.variants.2.sku', 'SKU-C')
            ->assertJsonPath('data.variants.0.options_summary', null)
            ->assertJsonPath('data.variants.0.attribute_values', []);
    }

    public function test_staff_can_read_catalog_but_cannot_delete_categories(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $category = Category::create(['name' => 'Đồ gia dụng', 'slug' => 'do-gia-dung']);

        $this->getJson($this->adminUrl('admin/categories'))->assertOk();
        $this->deleteJson($this->adminUrl('admin/categories/'.$category->id))->assertForbidden();

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'slug' => 'do-gia-dung']);
    }
}
