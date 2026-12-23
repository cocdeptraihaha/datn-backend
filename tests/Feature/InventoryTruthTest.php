<?php

namespace Tests\Feature;

use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\ProductVariant;
use Tests\TenantApiTestCase;

class InventoryTruthTest extends TenantApiTestCase
{
    public function test_storefront_cart_and_merchant_report_the_same_availability(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeCheckoutVariant(price: '100000.00', stock: 0);

        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 9,
            'committed' => 2,
            'available' => 7,
            'incoming' => 0,
        ]);

        $storefront = $this->getJson($this->tenantUrl($domain, 'products/'.$variant->product->slug))
            ->assertOk()
            ->json('data.variants.0');

        $merchant = $this->getJson($this->adminUrl('admin/inventory/levels?variant_id='.$variant->id))
            ->assertOk()
            ->json('data.0');

        $this->assertSame(7, $storefront['stock_quantity']);
        $this->assertSame(7, $storefront['available']);
        $this->assertSame(7, $merchant['available']);
    }

    public function test_checkout_reserves_from_levels_and_keeps_the_mirror_in_sync(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeCheckoutVariant(price: '100000.00', stock: 0);

        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 5,
            'committed' => 0,
            'available' => 5,
            'incoming' => 0,
        ]);

        $sessionId = $this->makeCheckoutCart($variant, 2);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), [
            'Idempotency-Key' => 'inv-'.uniqid(),
        ])->assertCreated();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(5, $level->on_hand);
        $this->assertSame(2, $level->committed);
        $this->assertSame(3, $level->available);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_reservations', [
            'variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 2,
            'status' => 'reserved',
        ]);
    }

    public function test_cancel_releases_reserved_units_and_dispatch_consumes_them(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeCheckoutVariant(price: '100000.00', stock: 0);
        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 4,
            'committed' => 0,
            'available' => 4,
            'incoming' => 0,
        ]);

        [$cancelledId, $shippedId] = $this->placeTwoOrders($domain, $variant, $location);

        $this->putJson($this->adminUrl('admin/orders/'.$cancelledId.'/status'), ['status' => 'cancelled'])
            ->assertOk();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(4, $level->on_hand, 'Cancel must not remove physical stock.');
        $this->assertSame(1, $level->committed, 'Only the other order stays reserved.');

        $this->putJson($this->adminUrl('admin/orders/'.$shippedId.'/status'), ['status' => 'confirmed'])->assertOk();
        $this->putJson($this->adminUrl('admin/orders/'.$shippedId.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(3, $level->on_hand);
        $this->assertSame(0, $level->committed);
        $this->assertSame(3, $level->available);
    }

    public function test_checkout_works_for_a_shop_with_no_configured_location(): void
    {
        // Freshly provisioned shops have zero locations; checkout must create a
        // safe default rather than fail as if the item were out of stock.
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->assertSame(0, Location::count());
        $variant = $this->makeCheckoutVariant(price: '100000.00', stock: 5);
        $sessionId = $this->makeCheckoutCart($variant, 2);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), [
            'Idempotency-Key' => 'noloc-'.uniqid(),
        ])->assertCreated();

        $this->assertSame(1, Location::count());
        $this->assertSame(3, $variant->fresh()->stock_quantity);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function placeTwoOrders(string $domain, ProductVariant $variant, Location $location): array
    {
        $ids = [];

        foreach ([1, 1] as $quantity) {
            $sessionId = $this->makeCheckoutCart($variant, $quantity);
            $ids[] = (int) $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), [
                'Idempotency-Key' => 'two-'.uniqid(),
            ])->assertCreated()->json('data.id');
        }

        return [$ids[0], $ids[1]];
    }

    private function makeLocation(): Location
    {
        return Location::create([
            'name' => 'Kho chính',
            'code' => 'MAIN-'.uniqid(),
            'is_default' => true,
            'is_active' => true,
            'is_fulfillment' => true,
        ]);
    }
}
