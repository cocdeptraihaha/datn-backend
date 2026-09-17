<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Tests\TestCase;

class TenantCatalogCrudTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_tenant_category_attribute_and_product_crud(): void
    {
        $id = 'shop-crud-' . uniqid();
        $tenant = Tenant::create(['id' => $id]);
        $domain = $id . '.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->artisan('tenants:migrate', ['--tenants' => [$id]]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        // 1. Category CRUD
        $catRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/categories", [
                'name' => 'Thời Trang Nam',
            ]);
        $catRes->assertStatus(201);
        $parentCatId = $catRes->json('category.id');

        $subCatRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/categories", [
                'name' => 'Áo Thun',
                'parent_id' => $parentCatId,
            ]);
        $subCatRes->assertStatus(201);
        $subCatId = $subCatRes->json('category.id');

        $this->app['auth']->forgetGuards();
        $treeRes = $this->getJson("http://{$domain}/api/categories?tree=1");
        $treeRes->assertStatus(200);
        $treeRes->assertJsonFragment(['name' => 'Thời Trang Nam']);
        $treeRes->assertJsonFragment(['name' => 'Áo Thun']);

        // 2. Attribute & Values CRUD
        $this->app['auth']->forgetGuards();
        $attrRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/attributes", [
                'name' => 'Kích cỡ',
                'code' => 'size',
                'type' => 'select',
            ]);
        $attrRes->assertStatus(201);
        $attrId = $attrRes->json('attribute.id');

        $valMRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/attributes/{$attrId}/values", [
                'value' => 'M',
                'label' => 'Size M',
            ]);
        $valMRes->assertStatus(201);
        $valMId = $valMRes->json('attribute_value.id');

        $valLRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/attributes/{$attrId}/values", [
                'value' => 'L',
                'label' => 'Size L',
            ]);
        $valLRes->assertStatus(201);
        $valLId = $valLRes->json('attribute_value.id');

        // 3. Product & Variants CRUD
        $prodRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/products", [
                'category_id' => $subCatId,
                'name' => 'Áo Thun Basic Cotton',
                'brand' => 'Local Brand',
                'base_price' => 199000,
                'specs' => [
                    'material' => '100% Cotton',
                    'origin' => 'Việt Nam',
                ],
                'variants' => [
                    [
                        'sku' => 'TSHIRT-M',
                        'price' => 199000,
                        'stock_quantity' => 50,
                        'attribute_value_ids' => [$valMId],
                    ],
                ],
            ]);
        $prodRes->assertStatus(201);
        $productId = $prodRes->json('product.id');
        $this->assertEquals('M', $prodRes->json('product.variants.0.options_summary.size'));

        // 4. Add Variant to Product
        $variantRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/products/{$productId}/variants", [
                'sku' => 'TSHIRT-L',
                'price' => 209000,
                'stock_quantity' => 30,
                'attribute_value_ids' => [$valLId],
            ]);
        $variantRes->assertStatus(201);
        $this->assertEquals('L', $variantRes->json('variant.options_summary.size'));

        // 5. Query Products via Storefront
        $this->app['auth']->forgetGuards();
        $storefrontRes = $this->getJson("http://{$domain}/api/products");
        $storefrontRes->assertStatus(200);
        $storefrontRes->assertJsonFragment(['sku' => 'TSHIRT-M']);
        $storefrontRes->assertJsonFragment(['sku' => 'TSHIRT-L']);

        // 6. Test RBAC protection
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $unauthorizedUser = User::factory()->create();
        $strangerToken = $unauthorizedUser->createToken('guest')->plainTextToken;

        $forbiddenRes = $this->withHeader('Authorization', 'Bearer ' . $strangerToken)
            ->postJson("http://{$domain}/api/admin/categories", [
                'name' => 'Hacker Category',
            ]);
        $forbiddenRes->assertStatus(403);

        $tenant->delete();
    }
}
