<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use Tests\TenantApiTestCase;

class CatalogApiTest extends TenantApiTestCase
{
    public function test_owner_can_create_category_and_product_with_variants(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $category = $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Điện thoại',
        ])->assertCreated()->json('category');

        $this->postJson($this->adminUrl('admin/products'), [
            'category_id' => $category['id'],
            'name' => 'Điện thoại mẫu',
            'brand' => 'Example',
            'base_price' => 12000000,
            'specs' => ['ram' => '8GB'],
            'variants' => [
                ['sku' => 'PHONE-BLACK-128', 'price' => 12000000, 'stock_quantity' => 4],
                ['sku' => 'PHONE-WHITE-128', 'price' => 12100000, 'stock_quantity' => 3],
            ],
        ])->assertCreated()
            ->assertJsonPath('product.name', 'Điện thoại mẫu')
            ->assertJsonCount(2, 'product.variants');

        $this->getJson($this->tenantUrl($domain, 'products'))
            ->assertOk()
            ->assertJsonFragment(['name' => 'Điện thoại mẫu']);
    }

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
            ->assertJsonPath('category.media.url', $media->url)
            ->json('category');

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

    public function test_admin_product_index_filters_by_category_slug(): void
    {
        $this->actingAsTenantRole('owner');

        $category = $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Điện thoại',
        ])->assertCreated()->json('category');

        $this->postJson($this->adminUrl('admin/products'), [
            'category_id' => $category['id'],
            'name' => 'Điện thoại mẫu',
            'base_price' => 12000000,
            'variants' => [
                ['sku' => 'PHONE-A', 'price' => 12000000, 'stock_quantity' => 1],
            ],
        ])->assertCreated();

        $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Sản phẩm khác',
            'base_price' => 1000,
            'variants' => [
                ['sku' => 'OTHER-A', 'price' => 1000, 'stock_quantity' => 1],
            ],
        ])->assertCreated();

        $this->getJson($this->adminUrl('admin/products?category_slug=dien-thoai'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Điện thoại mẫu');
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
