<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Tests\TestCase;

class CoreFlowIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_core_ecommerce_flow(): void
    {
        // 1. Setup Tenant and Admin
        $tenantId = 'shop-core-' . uniqid();
        $domain = "{$tenantId}.localhost";
        $tenant = Tenant::create(['id' => $tenantId]);
        $tenant->domains()->create(['domain' => $domain]);

        $this->artisan('tenants:migrate', ['--tenants' => [$tenantId]]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenantId,
            'role' => 'owner'
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        // 2. Admin Creates Product (Inventory set via stock_quantity)
        $prodRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/products", [
                'name' => 'Core Test Product',
                'base_price' => 50000,
                'variants' => [
                    [
                        'sku' => 'CORE-SKU-01',
                        'price' => 50000,
                        'stock_quantity' => 50,
                    ]
                ]
            ]);

        $prodRes->assertStatus(201);
        $variantId = $prodRes->json('product.variants.0.id');

        // 3. Storefront Adds to Cart & Checks out
        $this->app['auth']->forgetGuards();
        $sessionId = 'core-test-session';

        $tenant->run(function () use ($sessionId, $variantId) {
            $cart = Cart::create(['session_id' => $sessionId]);
            $cart->items()->create([
                'variant_id' => $variantId,
                'quantity' => 2
            ]);
        });

        $checkoutRes = $this->postJson("http://{$domain}/api/checkout", [
            'session_id' => $sessionId,
            'customer_name' => 'Caveman',
            'customer_phone' => '0901234567',
            'shipping_address' => [
                'address' => 'Cave 1',
                'city' => 'Stone City'
            ],
            'payment_method' => 'cod'
        ]);

        $checkoutRes->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'order' => ['id', 'order_number', 'grand_total']
            ]);

        $this->assertEquals(100000, $checkoutRes->json('order.grand_total'));

        $tenant->delete();
    }
}
