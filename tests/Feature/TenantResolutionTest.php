<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use Tests\TestCase;

class TenantResolutionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_shop1_domain_resolves_and_returns_only_shop1_products(): void
    {
        $id = 'shop-' . uniqid();
        $tenant = Tenant::create(['id' => $id]);
        $domain = $id . '.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->artisan('tenants:migrate', ['--tenants' => [$id]]);

        $tenant->run(function () {
            Product::create(['name' => 'Ao Thun Special', 'slug' => 'ao-thun', 'base_price' => 199000]);
        });

        $response = $this->get("http://{$domain}/api/products");

        $response->assertStatus(200);
        $response->assertJsonPath('tenant', $id);
        $response->assertJsonFragment(['name' => 'Ao Thun Special']);

        $tenant->delete();
    }

    public function test_central_domain_cannot_access_tenant_api(): void
    {
        $response = $this->get('http://localhost/api/products');

        $response->assertStatus(404);
    }
}
