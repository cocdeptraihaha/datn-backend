<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

class ReturnInventoryFlowTest extends TenantApiTestCase
{
    public function test_pending_return_can_be_restocked_once_through_follow_up_endpoint(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = Location::create([
            'name' => 'Default warehouse',
            'code' => 'DEFAULT',
            'is_default' => true,
        ]);
        $product = Product::create(['name' => 'Follow-up return', 'slug' => 'follow-up-return']);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'FOLLOW-UP-SKU',
            'price' => 100,
            'stock_quantity' => 0,
        ]);
        $order = Order::create([
            'order_number' => 'ORD-RETURN-PENDING',
            'customer_name' => 'Return Customer',
            'customer_phone' => '0900000006',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'product_name' => 'Follow-up return',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        $return = $this->postJson($this->tenantUrl($domain, 'admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Pending inspection',
        ])->assertCreated()->json('data');

        $url = $this->tenantUrl($domain, 'admin/returns/'.$return['id'].'/restock');
        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'restocked');
        $this->postJson($url)->assertBadRequest();

        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 1,
        ]);
    }

    public function test_restocked_return_restores_the_order_variant_to_default_location(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = Location::create([
            'name' => 'Default warehouse',
            'code' => 'DEFAULT',
            'is_default' => true,
        ]);
        $product = Product::create(['name' => 'Return item', 'slug' => 'return-item']);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'RETURN-SKU',
            'price' => 100,
            'stock_quantity' => 2,
        ]);
        $order = Order::create([
            'order_number' => 'ORD-RETURN-STOCK',
            'customer_name' => 'Return Customer',
            'customer_phone' => '0900000005',
            'grand_total' => 200,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'product_name' => 'Return item',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 2,
            'total' => 200,
        ]);

        $response = $this->postJson($this->tenantUrl($domain, 'admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Customer returned item',
            'status' => 'restocked',
        ])->assertCreated();

        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 2,
            'available' => 2,
        ]);
    }
}
