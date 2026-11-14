<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

class InventoryAndOrderApiTest extends TenantApiTestCase
{
    public function test_staff_inventory_adjustment_updates_available_balance_and_movement_log(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        [$location, $variant] = $this->createLocationAndVariant();

        $this->postJson($this->tenantUrl($domain, 'admin/inventory/adjust'), [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'qty' => 8,
            'type' => 'on_hand',
            'reason' => 'received',
        ])->assertOk()
            ->assertJsonPath('data.on_hand', 8)
            ->assertJsonPath('data.available', 8);

        $this->assertDatabaseHas('inventory_movements', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'quantity_delta' => 8,
            'balance_after' => 8,
        ]);
    }

    public function test_inventory_adjustment_rejects_unknown_type_and_missing_references(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $this->postJson($this->tenantUrl($domain, 'admin/inventory/adjust'), [
            'location_id' => 999,
            'variant_id' => 999,
            'qty' => 1,
            'type' => 'unknown',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['location_id', 'variant_id', 'type']);
    }

    public function test_cancelling_an_order_restores_variant_stock_only_once(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        [, $variant] = $this->createLocationAndVariant(stock: 3);
        $order = Order::create([
            'order_number' => 'ORD-TEST-001',
            'customer_name' => 'Test Customer',
            'customer_phone' => '0900000000',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => 200,
            'grand_total' => 200,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'product_name' => 'Test product',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 2,
            'total' => 200,
        ]);

        $url = $this->tenantUrl($domain, 'admin/orders/'.$order->id.'/status');
        $this->putJson($url, ['status' => 'cancelled'])->assertOk();
        $this->putJson($url, ['status' => 'cancelled'])->assertOk();

        $this->assertSame(5, $variant->fresh()->stock_quantity);
    }

    public function test_order_status_rejects_unknown_values(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = Order::create([
            'order_number' => 'ORD-TEST-002',
            'customer_name' => 'Test Customer',
            'customer_phone' => '0900000000',
            'grand_total' => 1,
            'shipping_address' => ['city' => 'HCMC'],
        ]);

        $this->putJson($this->tenantUrl($domain, 'admin/orders/'.$order->id.'/status'), [
            'status' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    private function createLocationAndVariant(int $stock = 0): array
    {
        $location = Location::create(['name' => 'Main warehouse', 'code' => 'MAIN']);
        $product = Product::create(['name' => 'Test product', 'slug' => 'test-product']);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.fake()->unique()->numerify('######'),
            'price' => 100,
            'stock_quantity' => $stock,
        ]);

        return [$location, $variant];
    }
}
