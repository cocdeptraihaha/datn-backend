<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\InventoryLevel;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Inventory\InventoryService;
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

    public function test_after_sale_hold_across_locations_is_released_once_and_cannot_be_committed_twice(): void
    {
        $this->actingAsTenantRole('owner');
        $primary = $this->makeLocation();
        $secondary = Location::create([
            'name' => 'Secondary', 'code' => 'SUB', 'is_default' => false,
            'is_active' => true, 'is_fulfillment' => true,
        ]);
        $variant = $this->makeCheckoutVariant(price: '100000.00', stock: 0);
        foreach ([$primary->id => 3, $secondary->id => 4] as $id => $quantity) {
            InventoryLevel::create([
                'location_id' => $id, 'variant_id' => $variant->id,
                'on_hand' => $quantity, 'available' => $quantity, 'committed' => 0, 'incoming' => 0,
            ]);
        }

        $inventory = app(InventoryService::class);
        $available = fn () => InventoryLevel::where('variant_id', $variant->id)
            ->orderBy('location_id')->pluck('available')->all();
        $this->assertCount(2, $inventory->reserveAfterSale($variant->id, 5, 'hold-release'));
        $this->assertSame([0, 2], $available());
        $this->assertSame(2, $variant->fresh()->stock_quantity);
        $this->assertSame(2, $inventory->releaseAfterSale('hold-release'));
        $this->assertSame(0, $inventory->releaseAfterSale('hold-release'));
        $this->assertSame([3, 4], $available());
        $this->assertSame(7, $variant->fresh()->stock_quantity);

        $inventory->reserveAfterSale($variant->id, 5, 'hold-commit');
        $this->assertSame(2, $inventory->commitAfterSale('hold-commit'));
        try {
            $inventory->commitAfterSale('hold-commit');
            $this->fail('A consumed hold must not be committed twice.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('RESERVATION_MISSING', $exception->getMessage());
        }
        $this->assertSame([0, 2], $available());
        $this->assertSame(2, (int) InventoryLevel::where('variant_id', $variant->id)->sum('on_hand'));
        $this->assertSame(2, $variant->fresh()->stock_quantity);
    }

    public function test_disabled_warehouses_are_not_treated_as_legacy_stock(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $inactive = $this->makeLocation();
        $inactive->update(['is_active' => false]);
        $nonFulfillment = Location::create([
            'name' => 'Non-fulfillment', 'code' => 'NON-FULFILLMENT', 'is_active' => true, 'is_fulfillment' => false,
        ]);
        $managed = $this->makeCheckoutVariant(stock: 20);
        $legacy = $this->makeCheckoutVariant(stock: 4);
        foreach ([$inactive, $nonFulfillment] as $location) {
            InventoryLevel::create([
                'location_id' => $location->id, 'variant_id' => $managed->id,
                'on_hand' => 10, 'committed' => 0, 'available' => 10,
            ]);
        }

        $inventory = app(InventoryService::class);
        $this->assertSame([$managed->id => 0, $legacy->id => 4], $inventory->availableForMany([$managed->id, $legacy->id]));
        $this->assertSame(0, $inventory->availableFor($managed->id));
        $this->getJson($this->tenantUrl($domain, 'products/'.$managed->product->slug))
            ->assertOk()->assertJsonPath('data.variants.0.available', 0)
            ->assertJsonPath('data.variants.0.stock_quantity', 0);

        $sessionId = $this->makeCheckoutCart($managed);
        $item = CartItem::query()->where('variant_id', $managed->id)->sole();

        $this->withHeader('X-Cart-Session', $sessionId)
            ->getJson($this->tenantUrl($domain, 'cart'))
            ->assertOk()->assertJsonPath('data.items.0.variant.stock_quantity', 0);
        $this->postJson($this->tenantUrl($domain, 'cart/items'), [
            'variant_id' => $managed->id, 'quantity' => 1,
        ])->assertStatus(422);
        $this->putJson($this->tenantUrl($domain, 'cart/items/'.$item->id), ['quantity' => 2])
            ->assertStatus(422);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $sessionId])
            ->assertStatus(422)->assertJsonPath('code', 'line_insufficient_stock');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), [
            'Idempotency-Key' => 'blocked-warehouse-order',
        ])->assertStatus(422)->assertJsonPath('code', 'line_insufficient_stock');

        $this->assertSame(20, $managed->fresh()->stock_quantity, 'Public reads must not write the mirror.');
        $this->assertSame(20, (int) InventoryLevel::where('variant_id', $managed->id)->sum('on_hand'));
        $this->assertSame(0, InventoryReservation::count());
        $this->assertSame(0, Order::count());
        $this->assertSame(1, $item->fresh()->quantity);
    }

    public function test_toggling_location_sellability_refreshes_stock_without_moving_physical_inventory(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $primary = $this->makeLocation();
        $secondary = Location::create([
            'name' => 'Secondary', 'code' => 'SECONDARY', 'is_active' => true, 'is_fulfillment' => true,
        ]);
        $variant = $this->makeCheckoutVariant(stock: 99);
        foreach ([[$primary, 7, 2], [$secondary, 4, 0]] as [$location, $onHand, $committed]) {
            InventoryLevel::create([
                'location_id' => $location->id, 'variant_id' => $variant->id,
                'on_hand' => $onHand, 'committed' => $committed, 'available' => $onHand - $committed,
            ]);
        }

        $sessionId = $this->makeCheckoutCart($variant);
        $inventory = app(InventoryService::class);
        $this->assertSame(9, $inventory->availableFor($variant->id));

        $this->putJson($this->adminUrl('admin/locations/'.$primary->id), ['is_active' => false])->assertOk();
        $this->assertSame(4, $variant->fresh()->stock_quantity);
        $this->withHeader('X-Cart-Session', $sessionId)
            ->getJson($this->tenantUrl($domain, 'cart'))
            ->assertOk()->assertJsonPath('data.items.0.variant.stock_quantity', 4);

        $this->putJson($this->adminUrl('admin/locations/'.$secondary->id), ['is_fulfillment' => false])->assertOk();
        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->getJson($this->tenantUrl($domain, 'products/'.$variant->product->slug))
            ->assertOk()->assertJsonPath('data.variants.0.available', 0);

        $this->putJson($this->adminUrl('admin/locations/'.$primary->id), ['is_active' => true])->assertOk();
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(5, $inventory->availableFor($variant->id));
        $this->assertSame(11, (int) InventoryLevel::where('variant_id', $variant->id)->sum('on_hand'));
        $this->assertSame(2, (int) InventoryLevel::where('variant_id', $variant->id)->sum('committed'));
    }

    public function test_legacy_backfill_never_copies_stock_from_an_existing_disabled_location(): void
    {
        $this->actingAsTenantRole('owner');
        $primary = $this->makeLocation();
        $inactive = Location::create([
            'name' => 'Inactive', 'code' => 'INACTIVE', 'is_active' => false, 'is_fulfillment' => true,
        ]);
        $managed = $this->makeCheckoutVariant(stock: 8);
        $legacy = $this->makeCheckoutVariant(stock: 3);
        InventoryLevel::create([
            'location_id' => $inactive->id, 'variant_id' => $managed->id,
            'on_hand' => 8, 'committed' => 0, 'available' => 8,
        ]);

        $inventory = app(InventoryService::class);
        $dry = $inventory->backfillLegacyStock();
        $this->assertSame(1, $dry['created']);
        $this->assertSame(['available' => 0, 'stock_quantity' => 8], $dry['drift'][$managed->id]);
        $this->assertSame(1, InventoryLevel::count());

        $this->assertSame(1, $inventory->backfillLegacyStock(true)['created']);
        $this->assertSame(0, $inventory->backfillLegacyStock(true)['created']);
        $this->assertDatabaseMissing('inventory_levels', ['variant_id' => $managed->id, 'location_id' => $primary->id]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $legacy->id, 'location_id' => $primary->id, 'on_hand' => 3]);
        $this->assertSame(0, $inventory->availableFor($managed->id));
        $this->assertSame(3, $inventory->availableFor($legacy->id));
    }

    public function test_legacy_checkout_materializes_only_into_a_fulfillment_location(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $default = $this->makeLocation();
        $default->update(['is_fulfillment' => false]);
        $variant = $this->makeCheckoutVariant(stock: 3);
        $sessionId = $this->makeCheckoutCart($variant, 2);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionId), [
            'Idempotency-Key' => 'legacy-fulfillment-order',
        ])->assertCreated();

        $level = InventoryLevel::where('variant_id', $variant->id)->sole();
        $this->assertNotSame($default->id, $level->location_id);
        $this->assertTrue($level->location->is_active);
        $this->assertTrue($level->location->is_fulfillment);
        $this->assertSame(1, $variant->fresh()->stock_quantity);
    }

    public function test_deleting_last_location_clears_mirror_and_cannot_destroy_active_holds(): void
    {
        $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeCheckoutVariant(stock: 5);
        InventoryLevel::create([
            'location_id' => $location->id, 'variant_id' => $variant->id,
            'on_hand' => 5, 'committed' => 0, 'available' => 5,
        ]);

        $inventory = app(InventoryService::class);
        $inventory->reserveAfterSale($variant->id, 2, 'location-hold');
        $this->deleteJson($this->adminUrl('admin/locations/'.$location->id))
            ->assertStatus(422)->assertJsonValidationErrors('location');
        $this->assertDatabaseHas('inventory_reservations', [
            'location_id' => $location->id, 'status' => 'reserved', 'quantity' => 2,
        ]);
        $this->assertDatabaseHas('inventory_levels', ['location_id' => $location->id, 'available' => 3]);

        $inventory->releaseAfterSale('location-hold');
        $this->deleteJson($this->adminUrl('admin/locations/'.$location->id))->assertNoContent();

        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, $inventory->availableFor($variant->id));
        $this->assertSame(0, InventoryLevel::where('variant_id', $variant->id)->count());
    }

    public function test_legacy_order_cancel_does_not_duplicate_existing_stock_into_default_location(): void
    {
        $this->actingAsTenantRole('owner');
        $default = $this->makeLocation();
        $secondary = Location::create([
            'name' => 'Secondary', 'code' => 'SECONDARY', 'is_active' => true, 'is_fulfillment' => true,
        ]);
        $variant = $this->makeCheckoutVariant(stock: 5);
        InventoryLevel::create([
            'location_id' => $secondary->id, 'variant_id' => $variant->id,
            'on_hand' => 5, 'committed' => 0, 'available' => 5,
        ]);
        $order = Order::create([
            'order_number' => 'LEGACY-RESTORE-001', 'customer_name' => 'Test customer',
            'customer_phone' => '0900000000', 'status' => 'open', 'payment_method' => 'cod',
            'subtotal' => 200000, 'grand_total' => 200000, 'shipping_address' => ['address' => 'Test address'],
        ]);
        $order->items()->create([
            'variant_id' => $variant->id, 'product_name' => 'Legacy order item',
            'sku' => $variant->sku, 'price' => 100000, 'quantity' => 2, 'total' => 200000,
        ]);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled'])
            ->assertOk();
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'location_id' => $default->id, 'on_hand' => 2]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'location_id' => $secondary->id, 'on_hand' => 5]);
        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(7, app(InventoryService::class)->availableFor($variant->id));
    }

    public function test_two_quoted_carts_cannot_both_reserve_the_last_sellable_unit(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeCheckoutVariant(stock: 20);
        // Stale mirrored/stored availability is deliberately inconsistent
        // with physical balance; readers and allocator must use free units.
        InventoryLevel::create([
            'location_id' => $location->id, 'variant_id' => $variant->id,
            'on_hand' => 2, 'committed' => 1, 'available' => 20,
        ]);
        $this->assertSame(1, app(InventoryService::class)->availableFor($variant->id));
        $this->getJson($this->tenantUrl($domain, 'products/'.$variant->product->slug))
            ->assertOk()->assertJsonPath('data.variants.0.available', 1);

        $sessionA = $this->makeCheckoutCart($variant);
        $sessionB = $this->makeCheckoutCart($variant);
        $quoteA = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $sessionA])
            ->assertOk()->json('data.token');
        $quoteB = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $sessionB])
            ->assertOk()->json('data.token');

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionA, ['quote_token' => $quoteA]), [
            'Idempotency-Key' => 'last-unit-first',
        ])->assertCreated();
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionB, ['quote_token' => $quoteB]), [
            'Idempotency-Key' => 'last-unit-second',
        ])->assertStatus(422)->assertJsonPath('code', 'line_insufficient_stock');
        $this->assertSame(1, Order::count());
        $this->assertSame(1, InventoryReservation::count());
        $this->assertSame(0, app(InventoryService::class)->availableFor($variant->id));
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
