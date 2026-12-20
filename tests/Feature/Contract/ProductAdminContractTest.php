<?php

namespace Tests\Feature\Contract;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use App\Services\Tenant\StorefrontCache;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\CreatesProductFixtures;
use Tests\TenantApiTestCase;

class ProductAdminContractTest extends TenantApiTestCase
{
    use AssertsJsonShape, CreatesProductFixtures;

    private const PRODUCT_KEYS = [
        'id', 'category_id', 'name', 'slug', 'description', 'brand',
        'base_price', 'specs', 'is_active', 'created_at', 'updated_at',
    ];

    public function test_index_is_a_paginated_envelope(): void
    {
        $this->actingAsTenantRole('owner');
        $this->makeProduct('Áo');

        $response = $this->getJson($this->adminUrl('admin/products'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, [...self::PRODUCT_KEYS, 'category', 'thumbnail', 'variants']);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_index_filters_by_category_slug(): void
    {
        $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Áo', 'slug' => 'ao']);
        Product::create(['name' => 'Trong nhóm', 'slug' => 'trong-nhom', 'category_id' => $category->id]);
        Product::create(['name' => 'Ngoài nhóm', 'slug' => 'ngoai-nhom']);

        $this->getJson($this->adminUrl('admin/products?category_slug=ao'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Trong nhóm');
    }

    public function test_store_returns_the_product_in_data(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $category = $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Điện thoại',
        ])->assertCreated()->json('data');

        $response = $this->postJson($this->adminUrl('admin/products'), [
            'category_id' => $category['id'],
            'name' => 'Điện thoại mẫu',
            'brand' => 'Example',
            'base_price' => 12000000,
            'specs' => ['ram' => '8GB'],
            'variants' => [
                ['sku' => 'PHONE-BLACK', 'price' => 12000000, 'stock_quantity' => 4],
                ['sku' => 'PHONE-WHITE', 'price' => 12100000, 'stock_quantity' => 3],
            ],
        ])->assertCreated();

        $response->assertJsonPath('message', 'Tạo sản phẩm thành công');
        $this->assertJsonKeys($response, [...self::PRODUCT_KEYS, 'category', 'images', 'variants']);
        $response->assertJsonPath('data.name', 'Điện thoại mẫu');
        $response->assertJsonPath('data.slug', 'dien-thoai-mau');
        $response->assertJsonPath('data.category_id', $category['id']);
        $response->assertJsonPath('data.specs.ram', '8GB');
        $response->assertJsonCount(2, 'data.variants');
        $response->assertJsonPath('data.base_price', '12000000.00');

        $this->getJson($this->tenantUrl($domain, 'products'))
            ->assertOk()
            ->assertJsonFragment(['name' => 'Điện thoại mẫu']);
    }

    public function test_show_returns_a_bare_product_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Máy tính');

        $response = $this->getJson($this->adminUrl('admin/products/'.$product->id))->assertOk();

        $this->assertEnvelope($response);
        $response->assertJsonPath('data.id', $product->id);
        $this->assertArrayHasKey('images', $response->json('data'));
        $this->assertArrayHasKey('thumbnail', $response->json('data'));
    }

    public function test_update_returns_the_product_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Cũ', 100000);

        $response = $this->putJson($this->adminUrl('admin/products/'.$product->id), [
            'name' => 'Mới',
            'base_price' => 200000,
        ])->assertOk();

        $response->assertJsonPath('message', 'Cập nhật sản phẩm thành công');
        $response->assertJsonPath('data.name', 'Mới');
        $response->assertJsonPath('data.base_price', '200000.00');
    }

    public function test_store_variant_returns_the_variant_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo');

        $response = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/variants'), [
            'sku' => 'SKU-NEW-1',
            'price' => 99000,
        ])->assertCreated();

        $response->assertJsonPath('message', 'Thêm biến thể sản phẩm thành công');
        $response->assertJsonPath('data.sku', 'SKU-NEW-1');
        $response->assertJsonPath('data.price', '99000.00');
    }

    public function test_duplicate_sku_is_rejected_on_variant_store(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo');

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/variants'), [
            'sku' => 'SKU-DUP',
            'price' => 1000,
        ])->assertCreated();

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/variants'), [
            'sku' => 'SKU-DUP',
            'price' => 1000,
        ])->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    }

    public function test_update_variant_ignores_its_own_sku(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo');

        $variantId = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/variants'), [
            'sku' => 'SKU-KEEP',
            'price' => 1000,
        ])->json('data.id');

        $this->putJson($this->adminUrl('admin/products/'.$product->id.'/variants/'.$variantId), [
            'sku' => 'SKU-KEEP',
            'price' => 2000,
        ])->assertOk()->assertJsonPath('data.price', '2000.00');
    }

    public function test_store_suffixes_duplicate_slugs(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/products'), ['name' => 'Áo'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'ao');

        $this->postJson($this->adminUrl('admin/products'), ['name' => 'Áo'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'ao-1');
    }

    public function test_store_rolls_back_product_and_keeps_storefront_cache_when_variant_fails(): void
    {
        $this->actingAsTenantRole('owner');
        $existing = $this->makeProduct('Sản phẩm có sẵn');
        $existing->variants()->create([
            'sku' => 'DUP-SKU',
            'price' => 1000,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);
        $generation = StorefrontCache::version();

        $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Sản phẩm lỗi',
            'variants' => [['sku' => 'DUP-SKU', 'price' => 1000]],
        ])->assertStatus(500);

        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseMissing('products', ['name' => 'Sản phẩm lỗi']);
        $this->assertSame($generation, StorefrontCache::version());
    }

    public function test_duplicate_sku_inside_the_payload_is_rejected_on_store(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Trùng',
            'variants' => [
                ['sku' => 'SAME', 'price' => 1000],
                ['sku' => 'SAME', 'price' => 2000],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['variants.0.sku']);
    }

    public function test_destroy_keeps_the_message_only_body(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Xoá');

        $this->deleteJson($this->adminUrl('admin/products/'.$product->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa sản phẩm thành công']);
    }

    public function test_simple_product_keeps_its_default_variant_price_in_sync(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Đơn giản', 100000);

        $product->variants()->create([
            'sku' => 'SIMPLE-DEF',
            'price' => 100000,
            'stock_quantity' => 7,
            'is_active' => true,
        ]);

        $this->putJson($this->adminUrl('admin/products/'.$product->id), [
            'base_price' => 250000,
        ])->assertOk();

        $variant = $product->variants()->first();
        $this->assertSame('250000.00', $variant->price);
        $this->assertSame(7, $variant->stock_quantity);
    }

    public function test_product_update_omitting_attribute_value_ids_preserves_options_and_links(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đỏ']);
        $black = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đen']);
        $medium = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M']);

        $product = $this->makeProduct('Áo ba biến thể', 150000);

        $linked = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LINKED-RED-M',
            'price' => 150000,
            'stock_quantity' => 3,
            'options_summary' => ['color' => 'Đỏ', 'size' => 'M'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $linked->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id]);
        VariantAttributeValue::create(['variant_id' => $linked->id, 'attribute_id' => $size->id, 'attribute_value_id' => $medium->id]);

        $legacyBlack = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LEGACY-BLACK-L',
            'price' => 160000,
            'stock_quantity' => 4,
            'options_summary' => ['color' => 'Đen', 'size' => 'L'],
            'is_active' => true,
        ]);

        $legacyWhite = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LEGACY-WHITE-S',
            'price' => 170000,
            'stock_quantity' => 5,
            'options_summary' => ['color' => 'Trắng', 'size' => 'S'],
            'is_active' => true,
        ]);

        $this->putJson($this->adminUrl('admin/products/'.$product->id), [
            'name' => 'Áo ba biến thể',
            'slug' => $product->slug,
            'base_price' => 180000,
            'variants' => [
                ['id' => $linked->id, 'sku' => 'LINKED-RED-M', 'price' => 190000, 'stock_quantity' => 6, 'is_active' => true],
                ['id' => $legacyBlack->id, 'sku' => 'LEGACY-BLACK-L', 'price' => 200000, 'stock_quantity' => 7, 'is_active' => true],
                ['id' => $legacyWhite->id, 'sku' => 'LEGACY-WHITE-S', 'price' => 210000, 'stock_quantity' => 8, 'is_active' => true],
            ],
        ])->assertOk();

        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $linked->fresh()->options_summary);
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $legacyBlack->fresh()->options_summary);
        $this->assertSame(['color' => 'Trắng', 'size' => 'S'], $legacyWhite->fresh()->options_summary);
        $this->assertDatabaseCount('variant_attribute_values', 2);
        $this->assertDatabaseHas('product_variants', ['id' => $legacyBlack->id, 'stock_quantity' => 7]);

        $admin = collect($this->getJson($this->adminUrl('admin/products/'.$product->id))->assertOk()->json('data.variants'))
            ->keyBy('sku');

        $this->assertCount(3, $admin);
        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $admin['LINKED-RED-M']['options_summary']);
        $this->assertSame([$color->id, $size->id], collect($admin['LINKED-RED-M']['attribute_values'])
            ->pluck('attribute_id')->sort()->values()->all());
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $admin['LEGACY-BLACK-L']['options_summary']);
        $this->assertSame([], $admin['LEGACY-BLACK-L']['attribute_values']);

        $storefront = collect($this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))->assertOk()->json('data.variants'))
            ->keyBy('sku');

        $this->assertCount(3, $storefront);
        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $storefront['LINKED-RED-M']['options_summary']);
        $this->assertCount(2, $storefront['LINKED-RED-M']['attribute_values']);
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $storefront['LEGACY-BLACK-L']['options_summary']);
        $this->assertSame(['color' => 'Trắng', 'size' => 'S'], $storefront['LEGACY-WHITE-S']['options_summary']);
        $this->assertSame([], $storefront['LEGACY-WHITE-S']['attribute_values']);
    }

    public function test_product_update_with_empty_attribute_value_ids_clears_attributes_explicitly(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đỏ']);
        $medium = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M']);

        $product = $this->makeProduct('Áo xóa thuộc tính', 150000);

        $cleared = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CLEAR-ME',
            'price' => 150000,
            'stock_quantity' => 3,
            'options_summary' => ['color' => 'Đỏ', 'size' => 'M'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $cleared->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id]);
        VariantAttributeValue::create(['variant_id' => $cleared->id, 'attribute_id' => $size->id, 'attribute_value_id' => $medium->id]);

        $kept = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'KEEP-ME',
            'price' => 160000,
            'stock_quantity' => 4,
            'options_summary' => ['color' => 'Đen', 'size' => 'L'],
            'is_active' => true,
        ]);

        $this->putJson($this->adminUrl('admin/products/'.$product->id), [
            'name' => 'Áo xóa thuộc tính',
            'slug' => $product->slug,
            'base_price' => 150000,
            'variants' => [
                ['id' => $cleared->id, 'sku' => 'CLEAR-ME', 'price' => 150000, 'stock_quantity' => 3, 'is_active' => true, 'attribute_value_ids' => []],
                ['id' => $kept->id, 'sku' => 'KEEP-ME', 'price' => 160000, 'stock_quantity' => 4, 'is_active' => true],
            ],
        ])->assertOk();

        $this->assertSame([], $cleared->fresh()->options_summary);
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $kept->fresh()->options_summary);
        $this->assertDatabaseMissing('variant_attribute_values', ['variant_id' => $cleared->id]);

        $storefront = collect($this->getJson($this->tenantUrl($domain, 'products/'.$product->slug))->assertOk()->json('data.variants'))
            ->keyBy('sku');

        $this->assertSame([], $storefront['CLEAR-ME']['options_summary']);
        $this->assertSame([], $storefront['CLEAR-ME']['attribute_values']);
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $storefront['KEEP-ME']['options_summary']);
    }

    public function test_product_creation_with_attribute_value_ids_builds_options_summary_and_links(): void
    {
        $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đỏ']);
        $black = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đen']);
        $medium = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M']);
        $large = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'L']);

        $response = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Áo tạo mới',
            'base_price' => 150000,
            'variants' => [
                ['sku' => 'NEW-RED-M', 'price' => 150000, 'stock_quantity' => 3, 'attribute_value_ids' => [$red->id, $medium->id]],
                ['sku' => 'NEW-BLACK-L', 'price' => 160000, 'stock_quantity' => 4, 'attribute_value_ids' => [$black->id, $large->id]],
            ],
        ])->assertCreated();

        $variants = collect($response->json('data.variants'))->keyBy('sku');

        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $variants['NEW-RED-M']['options_summary']);
        $this->assertSame(['color' => 'Đen', 'size' => 'L'], $variants['NEW-BLACK-L']['options_summary']);
        $this->assertSame([$red->id, $medium->id], collect($variants['NEW-RED-M']['attribute_values'])->pluck('id')->sort()->values()->all());
        $this->assertSame([$black->id, $large->id], collect($variants['NEW-BLACK-L']['attribute_values'])->pluck('id')->sort()->values()->all());

        $this->assertDatabaseCount('variant_attribute_values', 4);
        $this->assertDatabaseHas('product_variants', ['sku' => 'NEW-RED-M', 'options_summary' => json_encode(['color' => 'Đỏ', 'size' => 'M'])]);
    }

    public function test_standalone_variant_update_preserves_omitted_and_clears_empty_attributes(): void
    {
        $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đỏ']);
        $medium = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M']);
        $product = $this->makeProduct('Áo cập nhật lẻ', 150000);

        $created = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/variants'), [
            'sku' => 'SINGLE-RED-M',
            'price' => 150000,
            'stock_quantity' => 3,
            'attribute_value_ids' => [$red->id, $medium->id],
        ])->assertCreated();

        $variantId = $created->json('data.id');
        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $created->json('data.options_summary'));
        $this->assertCount(2, $created->json('data.attribute_values'));

        $this->putJson($this->adminUrl('admin/products/'.$product->id.'/variants/'.$variantId), [
            'sku' => 'SINGLE-RED-M',
            'price' => 155000,
        ])->assertOk()
            ->assertJsonPath('data.options_summary.color', 'Đỏ')
            ->assertJsonPath('data.options_summary.size', 'M')
            ->assertJsonCount(2, 'data.attribute_values');

        $this->assertDatabaseCount('variant_attribute_values', 2);

        $this->putJson($this->adminUrl('admin/products/'.$product->id.'/variants/'.$variantId), [
            'sku' => 'SINGLE-RED-M',
            'price' => 155000,
            'attribute_value_ids' => [],
        ])->assertOk()
            ->assertJsonPath('data.options_summary', [])
            ->assertJsonPath('data.attribute_values', []);

        $this->assertDatabaseMissing('variant_attribute_values', ['variant_id' => $variantId]);
    }

    public function test_variant_update_cannot_target_a_variant_from_another_product(): void
    {
        $this->actingAsTenantRole('owner');
        $productA = $this->makeProduct('Sản phẩm A');
        $productB = $this->makeProduct('Sản phẩm B');
        $variantB = $productB->variants()->create([
            'sku' => 'OTHER-PRODUCT-SKU',
            'price' => 100000,
            'stock_quantity' => 4,
            'options_summary' => ['color' => 'Đỏ', 'size' => 'M'],
            'is_active' => true,
        ]);

        $this->putJson($this->adminUrl('admin/products/'.$productA->id.'/variants/'.$variantB->id), [
            'sku' => 'HIJACKED-SKU',
            'price' => 1,
            'attribute_value_ids' => [],
        ])->assertNotFound();

        $variantB->refresh();
        $this->assertSame('OTHER-PRODUCT-SKU', $variantB->sku);
        $this->assertSame('100000.00', $variantB->price);
        $this->assertSame(['color' => 'Đỏ', 'size' => 'M'], $variantB->options_summary);
        $this->assertSame($productB->id, $variantB->product_id);
    }
}
