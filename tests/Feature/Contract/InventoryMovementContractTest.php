<?php

namespace Tests\Feature\Contract;

use App\Http\Resources\InventoryMovementResource;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Tests\TenantApiTestCase;

class InventoryMovementContractTest extends TenantApiTestCase
{
    private const PATH = 'admin/inventory/movements';

    public function test_owner_reads_stable_paginated_history_without_exposing_actor_or_free_text(): void
    {
        [, $owner] = $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->catalog('Blue shirt', 'BLUE-SKU');
        $old = $this->movement($location, $variant, '2026-12-24 09:00:00', 'purchase_receive', 10, 10, [
            'reference_type' => 'demo_seed', 'reference_id' => 'sample-1',
        ]);
        $firstAtSameTime = $this->movement($location, $variant, '2026-12-25 09:00:00', 'after_sale_restock', 2, 8, [
            'reference_type' => 'after_sale_request', 'reference_id' => '123',
        ]);
        $latest = $this->movement($location, $variant, '2026-12-25 09:00:00', 'manual_adjustment', -3, 5, [
            'reference_type' => 'private-note@example.invalid',
            'reference_id' => 'secret-note',
            'created_by' => $owner->id,
        ]);

        $response = $this->getJson($this->adminUrl(self::PATH.'?per_page=2&page=1'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.1.id', $firstAtSameTime->id)
            ->assertJsonPath('data.0.quantity_delta', -3)
            ->assertJsonPath('data.0.balance_before', 8)
            ->assertJsonPath('data.0.balance_after', 5)
            ->assertJsonPath('data.0.variant.sku', 'BLUE-SKU')
            ->assertJsonPath('data.0.variant.product_name', 'Blue shirt')
            ->assertJsonPath('data.0.location.name', $location->name)
            ->assertJsonPath('data.0.created_at', '2026-12-25T09:00:00+00:00')
            ->assertJsonPath('data.0.reference', null)
            ->assertJsonPath('data.1.reference', ['kind' => 'after_sale_request', 'id' => '123'])
            ->assertJsonMissingPath('data.0.created_by')
            ->assertJsonMissingPath('data.0.reference_type')
            ->assertJsonMissingPath('data.0.reference_id');
        $this->assertStringNotContainsString('private-note@example.invalid', $response->getContent());
        $this->assertStringNotContainsString('secret-note', $response->getContent());

        $this->getJson($this->adminUrl(self::PATH.'?per_page=2&page=2'))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $old->id)
            ->assertJsonPath('data.0.reference', ['kind' => 'demo_seed', 'id' => null]);

        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_catalog_action_and_vietnam_calendar_date_filters_are_composable(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->catalog('Blue shirt', 'SKU%_LITERAL');
        [$otherLocation, $otherVariant] = $this->catalog('Red jacket', 'SKUXXLITERAL');
        $this->movement($location, $variant, '2026-12-24 16:59:59', 'manual_adjustment', 1, 1);
        $start = $this->movement($location, $variant, '2026-12-24 17:00:00', 'manual_adjustment', 1, 2);
        $end = $this->movement($location, $variant, '2026-12-25 16:59:59', 'order_fulfill', -1, 1);
        $this->movement($location, $variant, '2026-12-25 17:00:00', 'manual_adjustment', 1, 2);
        $this->movement($otherLocation, $otherVariant, '2026-12-25 13:00:00', 'manual_adjustment', 3, 3);
        $this->movement($otherLocation, $otherVariant, '2026-12-25 13:00:00', 'old_import', 0, 3);

        $this->getJson($this->adminUrl(self::PATH.'?search=blue+shirt&from=2026-12-25&to=2026-12-25'))
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $end->id)
            ->assertJsonPath('data.1.id', $start->id);
        $params = http_build_query([
            'search' => 'sku%_',
            'action_type' => 'manual_adjustment',
            'from' => '2026-12-25',
            'to' => '2026-12-25',
            'variant_id' => $variant->id,
            'product_id' => $variant->product_id,
            'location_id' => $location->id,
        ]);
        $this->getJson($this->adminUrl(self::PATH.'?'.$params))->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $start->id);

        $this->getJson($this->adminUrl(self::PATH.'?action_type=other'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action_type', 'other')
            ->assertJsonPath('data.0.balance_before', null);
        $this->getJson($this->adminUrl(self::PATH.'?search=absent'))
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    }

    public function test_invalid_filters_are_rejected_and_empty_tenant_has_no_history(): void
    {
        $this->actingAsTenantRole('owner');
        $this->getJson($this->adminUrl(self::PATH))->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        $this->getJson($this->adminUrl(self::PATH.'?per_page=101&page=10001&variant_id=-1&action_type=invalid&from=2026-02-30'))
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'page', 'variant_id', 'action_type', 'from']);
        $this->getJson($this->adminUrl(self::PATH.'?from=2026-12-25&to=2026-12-24'))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson($this->adminUrl(self::PATH.'?from=2024-01-01&to=2026-12-25'))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_inventory_read_permission_is_required_and_does_not_grant_write(): void
    {
        $this->getJson($this->adminUrl(self::PATH))->assertUnauthorized();

        [$tenant, $staff] = $this->actingAsTenantRole('staff');
        UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $staff->id)
            ->update(['permissions' => json_encode(['orders.view'])]);
        $this->getJson($this->adminUrl(self::PATH))->assertForbidden();

        [$secondTenant, $secondStaff] = $this->actingAsTenantRole('staff');
        UserTenant::query()->where('tenant_id', $secondTenant->id)->where('user_id', $secondStaff->id)
            ->update(['permissions' => json_encode(['inventory.view'])]);
        $this->getJson($this->adminUrl(self::PATH))->assertOk();
        $this->postJson($this->adminUrl('admin/inventory/adjust'), [])->assertForbidden();
        $this->withHeader('X-Tenant-Id', $tenant->id)->getJson($this->adminUrl(self::PATH))->assertForbidden();
    }

    public function test_inventory_movement_resource_does_not_trigger_lazy_relation_queries(): void
    {
        $this->actingAsTenantRole('owner');
        [$location, $variant] = $this->catalog('Áo xanh', 'BLUE');
        $movement = $this->movement($location, $variant, '2026-12-25 09:00:00', 'purchase_receive', 3, 3);
        $unloaded = InventoryMovement::query()->findOrFail($movement->id);
        $partial = InventoryMovement::query()->with(['location', 'variant'])->findOrFail($movement->id);
        $loaded = InventoryMovement::query()->with(['location', 'variant.product'])->findOrFail($movement->id);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $data = InventoryMovementResource::make($unloaded)->resolve();
        $this->assertArrayNotHasKey('location', $data);
        $this->assertArrayNotHasKey('variant', $data);

        $data = InventoryMovementResource::make($partial)->resolve();
        $this->assertSame($location->name, $data['location']['name']);
        $this->assertSame('BLUE', $data['variant']['sku']);
        $this->assertNull($data['variant']['product_name']);

        $data = InventoryMovementResource::make($loaded)->resolve();
        $this->assertSame('Áo xanh', $data['variant']['product_name']);

        // Explicitly loaded null is represented as null, not a lazy query.
        $loaded->setRelation('location', null)->setRelation('variant', null);
        $data = InventoryMovementResource::make($loaded)->resolve();
        $this->assertNull($data['location']);
        $this->assertNull($data['variant']);

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    private function catalog(string $name, string $sku): array
    {
        $location = Location::create(['name' => 'Kho '.$name, 'code' => 'K-'.uniqid()]);
        $product = Product::create(['name' => $name, 'slug' => 'product-'.uniqid(), 'base_price' => 1000]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => $sku, 'price' => 1000, 'stock_quantity' => 0]);

        return [$location, $variant];
    }

    private function movement(Location $location, ProductVariant $variant, string $timestamp, string $action, int $delta, int $balance, array $extra = []): InventoryMovement
    {
        $movement = InventoryMovement::create(array_merge([
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'action_type' => $action,
            'quantity_delta' => $delta,
            'balance_after' => $balance,
        ], $extra));
        $movement->forceFill(['created_at' => $timestamp])->save();

        return $movement;
    }
}
