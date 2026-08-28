<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Database\Seeders\TenantCatalogSeeder;
use Tests\TestCase;

class TenantCatalogEavTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_tenant_eav_catalog_data_structure(): void
    {
        $id = 'shop-fashion-' . uniqid();
        $tenant = Tenant::create(['id' => $id]);
        $domain = $id . '.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->artisan('tenants:migrate', ['--tenants' => [$id]]);

        $tenant->run(function () {
            $seeder = new TenantCatalogSeeder();
            $seeder->run();
        });

        $response = $this->get("http://{$domain}/api/products");

        $response->assertStatus(200);
        $response->assertJsonPath('tenant', $id);

        // Assert fashion product and variants
        $response->assertJsonFragment(['name' => 'Áo Polo Nam Cao Cấp']);
        $response->assertJsonFragment(['brand' => 'Coolmate']);
        $response->assertJsonFragment(['origin' => 'Việt Nam']);
        $response->assertJsonFragment(['material' => '95% Cotton, 5% Spandex']);
        $response->assertJsonFragment(['sku' => 'POLO-RED-M']);
        $response->assertJsonFragment(['value' => 'Đỏ']);

        // Assert tech product and variants
        $response->assertJsonFragment(['name' => 'Laptop Gaming Pro 15']);
        $response->assertJsonFragment(['brand' => 'Asus']);
        $response->assertJsonFragment(['cpu' => 'Intel Core i7-14700HX']);
        $response->assertJsonFragment(['sku' => 'LP-16G-512G']);
        $response->assertJsonFragment(['value' => '16GB']);
        $response->assertJsonFragment(['value' => '512GB']);

        $tenant->delete();
    }
}
