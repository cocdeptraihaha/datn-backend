<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\InventoryService;
use Tests\TenantApiTestCase;

/**
 * Inventory truth: one number at storefront, cart and merchant, and the
 * checkout switch to reservation-backed levels behaves safely.
 */
class InventoryTruthTest extends TenantApiTestCase
{
    public function test_storefront_cart_and_merchant_report_the_same_availability(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();
        $variant = $this->makeVariant(stock: 0);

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
        $variant = $this->makeVariant(stock: 0);

        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 5,
            'committed' => 0,
            'available' => 5,
            'incoming' => 0,
        ]);

        $sessionId = $this->makeCart($variant, 2);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->payload($sessionId), [
            'Idempotency-Key' => 'inv-'.uniqid(),
        ])->assertCreated();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(5, $level->on_hand);
        $this->assertSame(2, $level->committed);
        $this->assertSame(3, $level->available);
        // Compatibility mirror reflects available, not a second source.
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
        $variant = $this->makeVariant(stock: 0);
        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 4,
            'committed' => 0,
            'available' => 4,
            'incoming' => 0,
        ]);

        [$cancelledId, $shippedId] = $this->placeTwoOrders($domain, $variant, $location);

        // Cancel one order: reserved units come back, on_hand untouched.
        $this->putJson($this->adminUrl('admin/orders/'.$cancelledId.'/status'), ['status' => 'cancelled'])
            ->assertOk();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(4, $level->on_hand, 'Cancel must not remove physical stock.');
        $this->assertSame(1, $level->committed, 'Only the other order stays reserved.');

        // Dispatch the other order: on_hand drops, committed clears for it.
        $this->putJson($this->adminUrl('admin/orders/'.$shippedId.'/status'), ['status' => 'confirmed'])->assertOk();
        $this->putJson($this->adminUrl('admin/orders/'.$shippedId.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();

        $level = InventoryLevel::query()->where('variant_id', $variant->id)->sole();
        $this->assertSame(3, $level->on_hand);
        $this->assertSame(0, $level->committed);
        $this->assertSame(3, $level->available);
    }

    public function test_backfill_is_additive_and_never_inflates_existing_levels(): void
    {
        $this->actingAsTenantRole('owner');
        $location = $this->makeLocation();

        $unmigrated = $this->makeVariant(stock: 6);
        $already = $this->makeVariant(stock: 99);

        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $already->id,
            'on_hand' => 2,
            'committed' => 0,
            'available' => 2,
            'incoming' => 0,
        ]);

        $report = app(InventoryService::class)->backfillLegacyStock(apply: true);

        $this->assertGreaterThanOrEqual(1, $report['created']);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $unmigrated->id, 'on_hand' => 6]);
        // The managed variant keeps its real balance, not the mirror 99.
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $already->id, 'on_hand' => 2]);
        $this->assertSame(2, (int) InventoryLevel::where('variant_id', $already->id)->sum('on_hand'));
    }

    public function test_checkout_works_for_a_shop_with_no_configured_location(): void
    {
        // Freshly provisioned shops have zero locations; checkout must create a
        // safe default rather than fail as if the item were out of stock.
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->assertSame(0, Location::count());
        $variant = $this->makeVariant(stock: 5);
        $sessionId = $this->makeCart($variant, 2);

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->payload($sessionId), [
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
            $sessionId = $this->makeCart($variant, $quantity);
            $ids[] = (int) $this->postJson($this->tenantUrl($domain, 'checkout'), $this->payload($sessionId), [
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

    private function makeVariant(int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Inventory product '.uniqid(),
            'slug' => 'inv-'.uniqid(),
            'base_price' => '100000.00',
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'INV-'.uniqid(),
            'price' => '100000.00',
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeCart(ProductVariant $variant, int $quantity): string
    {
        $sessionId = 'inv-session-'.uniqid();
        $cart = Cart::create(['session_id' => $sessionId]);
        CartItem::create(['cart_id' => $cart->id, 'variant_id' => $variant->id, 'quantity' => $quantity]);

        return $sessionId;
    }

    private function payload(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'customer_name' => 'Inventory Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => null,
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'HCM'],
            'payment_method' => 'cod',
        ];
    }
}
