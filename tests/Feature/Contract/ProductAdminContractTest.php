<?php

namespace Tests\Feature\Contract;

use App\Models\Category;
use App\Models\Product;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class ProductAdminContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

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
        // index load category + thumbnail + variants.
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
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Điện thoại mẫu',
            'base_price' => 12000000,
            'variants' => [
                ['sku' => 'PHONE-BLACK', 'price' => 12000000, 'stock_quantity' => 4],
                ['sku' => 'PHONE-WHITE', 'price' => 12100000, 'stock_quantity' => 3],
            ],
        ])->assertCreated();

        $response->assertJsonPath('message', 'Tạo sản phẩm thành công');
        // store chỉ load category + variants + images (không load thumbnail).
        $this->assertJsonKeys($response, [...self::PRODUCT_KEYS, 'category', 'images', 'variants']);
        $response->assertJsonPath('data.slug', 'dien-thoai-mau');
        $response->assertJsonCount(2, 'data.variants');
        // decimal:2 giữ dạng chuỗi.
        $response->assertJsonPath('data.base_price', '12000000.00');
    }

    public function test_show_returns_a_bare_product_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Máy tính');

        // Trước đây show trả model trần (không có key `product`); nay là {data}.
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

    public function test_duplicate_sku_inside_the_payload_is_rejected_on_store(): void
    {
        $this->actingAsTenantRole('owner');

        // store dùng `distinct`, nên 2 SKU trùng trong cùng payload bị chặn.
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

        // Tạo variant mặc định "-DEF" đúng như UI tạo sản phẩm đơn giản.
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
        // Giữ nguyên tồn kho như hành vi cũ.
        $this->assertSame(7, $variant->stock_quantity);
    }

    private function makeProduct(string $name, float $price = 100000): Product
    {
        return Product::create([
            'name' => $name.' '.uniqid(),
            'slug' => 'sp-'.uniqid(),
            'base_price' => $price,
            'is_active' => true,
        ]);
    }
}
