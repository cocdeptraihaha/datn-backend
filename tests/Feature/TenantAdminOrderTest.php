<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Tests\TestCase;

class TenantAdminOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_tenant_admin_can_list_and_filter_orders(): void
    {
        $tenantId = 'shop-orders-' . uniqid();
        $domain = "{$tenantId}.localhost";

        $tenant = Tenant::create(['id' => $tenantId]);
        $tenant->domains()->create(['domain' => $domain]);

        $owner = User::factory()->create();
        UserTenant::create([
            'user_id' => $owner->id,
            'tenant_id' => $tenantId,
            'role' => 'owner',
        ]);
        $token = $owner->createToken('owner_token')->plainTextToken;

        // Create sample orders in tenant schema
        $tenant->run(function () {
            Order::create([
                'order_number' => 'ORD-001',
                'customer_name' => 'Nguyen Van A',
                'customer_phone' => '0912345678',
                'status' => 'open',
                'financial_status' => 'pending',
                'fulfillment_status' => 'unfulfilled',
                'payment_method' => 'cod',
                'subtotal' => 100000,
                'grand_total' => 100000,
                'shipping_address' => ['address' => '123 Le Loi'],
            ]);

            Order::create([
                'order_number' => 'ORD-002',
                'customer_name' => 'Tran Thi B',
                'customer_phone' => '0987654321',
                'status' => 'completed',
                'financial_status' => 'paid',
                'fulfillment_status' => 'delivered',
                'payment_method' => 'vnpay',
                'subtotal' => 250000,
                'grand_total' => 250000,
                'shipping_address' => ['address' => '456 Nguyen Hue'],
            ]);
        });

        // 1. List all orders
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->get("http://{$domain}/api/admin/orders");

        $response->assertStatus(200)
            ->assertJsonPath('status_counts.all', 2)
            ->assertJsonPath('status_counts.open', 1)
            ->assertJsonPath('status_counts.completed', 1);

        // 2. Filter by status
        $filterRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->get("http://{$domain}/api/admin/orders?status=open");
        $filterRes->assertStatus(200)
            ->assertJsonCount(1, 'orders.data');

        $tenant->delete();
    }

    public function test_updating_order_status_to_cancelled_restores_stock(): void
    {
        $tenantId = 'shop-cancel-' . uniqid();
        $domain = "{$tenantId}.localhost";

        $tenant = Tenant::create(['id' => $tenantId]);
        $tenant->domains()->create(['domain' => $domain]);

        $owner = User::factory()->create();
        UserTenant::create([
            'user_id' => $owner->id,
            'tenant_id' => $tenantId,
            'role' => 'owner',
        ]);
        $token = $owner->createToken('owner_token')->plainTextToken;

        $orderId = null;
        $variantId = null;

        $tenant->run(function () use (&$orderId, &$variantId) {
            $product = Product::create([
                'name' => 'Ao Thun Test',
                'slug' => 'ao-thun-test',
                'status' => 'active',
            ]);

            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'AO-THUN-M',
                'price' => 150000,
                'stock_quantity' => 10,
                'is_active' => true,
            ]);
            $variantId = $variant->id;

            $order = Order::create([
                'order_number' => 'ORD-CANCEL-001',
                'customer_name' => 'Le Van C',
                'customer_phone' => '0933333333',
                'status' => 'open',
                'financial_status' => 'pending',
                'fulfillment_status' => 'unfulfilled',
                'payment_method' => 'cod',
                'subtotal' => 300000,
                'grand_total' => 300000,
                'shipping_address' => ['address' => '789 Ba Thang Hai'],
            ]);

            $order->items()->create([
                'variant_id' => $variant->id,
                'product_name' => 'Ao Thun Test',
                'variant_title' => 'AO-THUN-M',
                'sku' => 'AO-THUN-M',
                'price' => 150000,
                'quantity' => 2,
                'total' => 300000,
            ]);

            $orderId = $order->id;
        });

        // 1. Update status to cancelled
        $cancelRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson("http://{$domain}/api/admin/orders/{$orderId}/status", [
                'status' => 'cancelled',
            ]);

        $cancelRes->assertStatus(200)
            ->assertJsonPath('order.status', 'cancelled');

        // Verify variant stock was incremented by 2 (10 -> 12)
        $tenant->run(function () use ($variantId) {
            $variant = ProductVariant::find($variantId);
            $this->assertEquals(12, $variant->stock_quantity);
        });

        $tenant->delete();
    }
}
