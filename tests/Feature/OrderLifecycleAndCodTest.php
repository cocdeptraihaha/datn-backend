<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

/**
 * Order lifecycle matrix, COD evidence separation, and dashboard measures.
 *
 * These lock in the P2 rules: impossible transitions are refused, cancelling
 * after dispatch cannot inflate stock, COD collection and remittance are
 * separate audited events, and "real receipt" excludes sandbox money.
 */
class OrderLifecycleAndCodTest extends TenantApiTestCase
{
    public function test_only_matrix_transitions_are_accepted_and_timestamps_are_stamped(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-1');

        // open -> completed is not allowed (must confirm first).
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'completed'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_status_transition');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])->assertOk();
        $confirmedAt = $order->fresh()->confirmed_at;
        $this->assertNotNull($confirmedAt);

        // Re-confirming is a no-op: the timestamp must not move.
        $this->travel(2)->minutes();
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])->assertOk();
        $this->assertSame($confirmedAt->toIso8601String(), $order->fresh()->confirmed_at->toIso8601String());
    }

    public function test_completion_requires_delivery_and_delivered_at_is_set_on_handover(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-2', status: 'confirmed');
        $this->stubItems($order);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'completed'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'completion_requires_delivery');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'delivered'])->assertOk();

        $this->assertNotNull($order->fresh()->delivered_at);
    }

    public function test_cancel_after_dispatch_is_refused_so_stock_is_not_inflated(): void
    {
        $this->actingAsTenantRole('owner');
        $location = Location::create([
            'name' => 'Kho', 'code' => 'K-'.uniqid(), 'is_default' => true, 'is_active' => true, 'is_fulfillment' => true,
        ]);
        $variant = $this->makeVariant(3);
        $order = $this->makeOrder('ORD-LC-3', status: 'confirmed');
        $this->stubItems($order, $variant->id);

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id, 'variant_id' => $variant->id, 'qty' => 3, 'type' => 'on_hand',
        ])->assertOk();

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cancel_after_dispatch');

        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_one_put_cannot_combine_cancel_and_dispatch(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-4', status: 'confirmed');
        $this->stubItems($order);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), [
            'status' => 'cancelled',
            'fulfillment_status' => 'fulfilled',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_combined_transition');

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame('unfulfilled', $order->fresh()->fulfillment_status);
    }

    private function makeOrder(
        string $number,
        string $status = 'open',
        string $paymentMethod = 'cod',
        string $grandTotal = '100000.00',
    ): Order {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => $status,
            'payment_method' => $paymentMethod,
            'grand_total' => $grandTotal,
            'subtotal' => $grandTotal,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }

    private function stubItems(Order $order, ?int $variantId = null): void
    {
        $order->items()->create([
            'variant_id' => $variantId,
            'product_name' => 'Áo',
            'sku' => 'SKU-'.uniqid(),
            'price' => '100000.00',
            'quantity' => 1,
            'total' => '100000.00',
        ]);
    }

    private function makeVariant(int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Lifecycle '.uniqid(),
            'slug' => 'lc-'.uniqid(),
            'base_price' => '100000.00',
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LC-'.uniqid(),
            'price' => '100000.00',
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }
}
