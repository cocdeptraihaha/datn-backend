<?php

namespace Tests\Feature;

use App\Models\Category;
use Tests\TenantApiTestCase;

class CatalogApiTest extends TenantApiTestCase
{
    public function test_owner_can_create_category_and_product_with_variants(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $category = $this->postJson($this->tenantUrl($domain, 'admin/categories'), [
            'name' => 'Điện thoại',
        ])->assertCreated()->json('category');

        $this->postJson($this->tenantUrl($domain, 'admin/products'), [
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

        $this->getJson($this->tenantUrl($domain, 'products?search=mẫu'))
            ->assertOk()
            ->assertJsonFragment(['name' => 'Điện thoại mẫu']);
    }

    public function test_product_validation_rejects_missing_name_and_negative_price(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $this->postJson($this->tenantUrl($domain, 'admin/products'), [
            'base_price' => -1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'base_price']);
    }

    public function test_staff_can_read_catalog_but_cannot_delete_categories(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $category = Category::create(['name' => 'Đồ gia dụng', 'slug' => 'do-gia-dung']);

        $this->getJson($this->tenantUrl($domain, 'admin/categories'))->assertOk();
        $this->deleteJson($this->tenantUrl($domain, 'admin/categories/'.$category->id))->assertForbidden();

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'slug' => 'do-gia-dung']);
    }
}
