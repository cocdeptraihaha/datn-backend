<?php

namespace Tests\Feature\Contract;

use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class InventoryContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const LEVEL_KEYS = [
        'id',
        'location_id',
        'variant_id',
        'on_hand',
        'committed',
        'available',
        'incoming',
        'created_at',
        'updated_at',
        'location',
        'variant',
    ];

    public function test_levels_returns_a_paginated_envelope_with_eager_loaded_relations(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->makeLocationAndVariant();

        InventoryLevel::create([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 12,
            'committed' => 2,
            'available' => 10,
            'incoming' => 0,
        ]);

        $response = $this->getJson($this->adminUrl('admin/inventory/levels'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, self::LEVEL_KEYS);
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.on_hand', 12);
        $response->assertJsonPath('data.0.available', 10);
        $response->assertJsonPath('data.0.location.id', $location->id);
        $response->assertJsonPath('data.0.variant.sku', $variant->sku);
    }

    public function test_levels_puts_the_location_list_in_meta_for_the_filter_dropdown(): void
    {
        $this->actingAsTenantRole('owner');
        [$location] = $this->makeLocationAndVariant('alpha');
        $this->makeLocationAndVariant('beta');

        $response = $this->getJson($this->adminUrl('admin/inventory/levels'))->assertOk();

        $this->assertJsonListKeys($response, ['id', 'name', 'code', 'address', 'province_id', 'district_id', 'is_fulfillment', 'is_default', 'is_active', 'created_at', 'updated_at'], 'meta.locations');
        $response->assertJsonCount(2, 'meta.locations');
        $this->assertContains($location->id, array_column($response->json('meta.locations'), 'id'));
    }

    public function test_levels_can_be_filtered_by_location_and_variant(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->makeLocationAndVariant();
        [, $otherVariant] = $this->makeLocationAndVariant('second');

        InventoryLevel::create(['location_id' => $location->id, 'variant_id' => $variant->id, 'on_hand' => 1]);
        InventoryLevel::create(['location_id' => $location->id, 'variant_id' => $otherVariant->id, 'on_hand' => 5]);

        $this->getJson($this->adminUrl('admin/inventory/levels?variant_id='.$variant->id))
            ->assertOk()->assertJsonCount(1, 'data');

        $this->getJson($this->adminUrl('admin/inventory/levels?location_id='.$location->id))
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_low_stock_filter_counts_variant_location_levels_at_or_below_threshold(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->makeLocationAndVariant('low');
        [, $out] = $this->makeLocationAndVariant('out');
        [, $healthy] = $this->makeLocationAndVariant('healthy');

        foreach ([[$variant, 10], [$out, 0], [$healthy, 11]] as [$item, $available]) {
            InventoryLevel::create([
                'location_id' => $location->id,
                'variant_id' => $item->id,
                'available' => $available,
                'on_hand' => $available,
            ]);
        }

        $response = $this->getJson($this->adminUrl('admin/inventory/levels?low_stock=1'))->assertOk();
        $response->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([0, 10], array_column($response->json('data'), 'available'));
        $this->getJson($this->adminUrl('admin/inventory/levels?low_stock=0'))->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_adjust_returns_the_level_inside_data(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->makeLocationAndVariant();

        $response = $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'qty' => 7,
            'type' => 'on_hand',
            'reason' => 'received',
        ])->assertOk();

        $response->assertJsonPath('message', 'Inventory adjusted successfully.');
        $this->assertJsonKeys($response, [
            'id', 'location_id', 'variant_id', 'on_hand', 'committed',
            'available', 'incoming', 'created_at', 'updated_at',
        ]);
        $response->assertJsonPath('data.on_hand', 7);
        $response->assertJsonPath('data.available', 7);
        $response->assertJsonPath('data.committed', 0);

        $this->assertDatabaseHas('inventory_movements', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'quantity_delta' => 7,
            'balance_after' => 7,
        ]);
    }

    public function test_staff_role_can_adjust_inventory(): void
    {
        $this->actingAsTenantRole('staff');
        [$location, $variant] = $this->makeLocationAndVariant();

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'qty' => 3,
            'type' => 'on_hand',
        ])->assertOk()->assertJsonPath('data.on_hand', 3);
    }

    public function test_committed_adjustment_recomputes_available(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->makeLocationAndVariant();

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'qty' => 10,
            'type' => 'on_hand',
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'qty' => 4,
            'type' => 'committed',
        ])->assertOk()
            ->assertJsonPath('data.on_hand', 10)
            ->assertJsonPath('data.committed', 4)
            ->assertJsonPath('data.available', 6);
    }

    public function test_adjust_rejects_unknown_type_and_missing_references(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => 999,
            'variant_id' => 999,
            'qty' => 1,
            'type' => 'unknown',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['location_id', 'variant_id', 'type']);
    }

    /**
     * @return array{0: Location, 1: ProductVariant}
     */
    private function makeLocationAndVariant(string $suffix = ''): array
    {
        $location = Location::create([
            'name' => 'Kho '.$suffix,
            'code' => 'K-'.$suffix.uniqid(),
        ]);

        $product = Product::create([
            'name' => 'Sản phẩm '.$suffix.uniqid(),
            'slug' => 'sp-'.$suffix.uniqid(),
            'base_price' => 1000,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.$suffix.uniqid(),
            'price' => 1000,
            'stock_quantity' => 0,
        ]);

        return [$location, $variant];
    }
}
