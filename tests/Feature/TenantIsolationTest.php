<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Product;
use App\Models\Order;
use App\Models\Category;
use App\Models\Location;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class TenantIsolationTest extends TestCase
{
    protected $tenantA;
    protected $tenantB;
    protected $userA;
    protected $userB;
    protected $productA;
    protected $orderA;

    protected function setUp(): void
    {
        parent::setUp();

        if (!file_exists(database_path('database.sqlite'))) {
            touch(database_path('database.sqlite'));
        }

        // Migrate central DB explicitly with paths
        Artisan::call('migrate:fresh', [
            '--database' => 'sqlite',
            '--path' => 'database/migrations'
        ]);

        // Clean up any existing tenants to avoid unique constraint violations
        $tenants = Tenant::all();
        foreach ($tenants as $t) {
            $t->delete();
        }

        // Create Tenant A
        $this->tenantA = Tenant::create([
            'id' => 'tenant_a_' . substr(md5(mt_rand()), 0, 8),
            'domain' => 'tenant-a-' . substr(md5(mt_rand()), 0, 8) . '.localhost'
        ]);
        $this->userA = User::factory()->create();
        $this->tenantA->users()->attach($this->userA, ['role' => 'admin']);

        tenancy()->initialize($this->tenantA);

        $category = Category::create([
            'name' => 'Category A',
            'slug' => 'category-a'
        ]);

        $this->productA = Product::create([
            'category_id' => $category->id,
            'name' => 'Product A',
            'slug' => 'product-a',
            'status' => 'active'
        ]);

        $location = Location::create([
            'name' => 'Location A',
            'code' => 'LOC-A'
        ]);

        $this->orderA = Order::create([
            'order_number' => 'ORD-1234',
            'customer_name' => 'John Doe',
            'customer_phone' => '0123456789',
            'grand_total' => 100000,
            'shipping_address' => json_encode(['address' => '123 Test St']),
            'status' => 'pending'
        ]);

        tenancy()->end();

        // Create Tenant B
        $this->tenantB = Tenant::create([
            'id' => 'tenant_b_' . substr(md5(mt_rand()), 0, 8),
            'domain' => 'tenant-b-' . substr(md5(mt_rand()), 0, 8) . '.localhost'
        ]);
        $this->userB = User::factory()->create();
        $this->tenantB->users()->attach($this->userB, ['role' => 'admin']);
    }

    protected function tearDown(): void
    {
        if ($this->tenantA) {
            $this->tenantA->delete();
        }
        if ($this->tenantB) {
            $this->tenantB->delete();
        }
        parent::tearDown();
    }

    public function test_tenant_b_cannot_get_tenant_a_product()
    {
        Sanctum::actingAs($this->userB, ['*']);

        $response = $this->withHeaders([
            'X-Tenant-Domain' => $this->tenantB->domain,
        ])->getJson("/api/products/{$this->productA->id}");

        $response->assertStatus(404);
    }

    public function test_tenant_b_cannot_get_tenant_a_order()
    {
        Sanctum::actingAs($this->userB, ['*']);

        $response = $this->withHeaders([
            'X-Tenant-Domain' => $this->tenantB->domain,
        ])->getJson("/api/orders/{$this->orderA->id}");

        $response->assertStatus(404);
    }

}
