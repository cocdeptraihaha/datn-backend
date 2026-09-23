<?php

namespace Tests\Feature;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantInventoryMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_tenant_inventory_and_locations_tables_exist_and_operate(): void
    {
        $tenantId = 'shop-inv-' . uniqid();
        $domain = "{$tenantId}.localhost";

        $tenant = Tenant::create(['id' => $tenantId]);
        $tenant->domains()->create(['domain' => $domain]);

        $tenant->run(function () {
            // Verify tables exist
            $this->assertTrue(Schema::hasTable('locations'));
            $this->assertTrue(Schema::hasTable('inventory_levels'));
            $this->assertTrue(Schema::hasTable('inventory_reservations'));
            $this->assertTrue(Schema::hasTable('inventory_movements'));
            $this->assertTrue(Schema::hasTable('stock_transfers'));
            $this->assertTrue(Schema::hasTable('stock_transfer_items'));

            // 1. Create Locations
            $loc1 = Location::create([
                'name' => 'Kho Tổng Hà Nội',
                'code' => 'WH-HN-01',
                'address' => '123 Cầu Giấy',
                'is_fulfillment' => true,
                'is_default' => true,
                'is_active' => true,
            ]);

            $loc2 = Location::create([
                'name' => 'Chi nhánh HCM',
                'code' => 'WH-HCM-01',
                'address' => '456 Quận 1',
                'is_fulfillment' => true,
                'is_default' => false,
                'is_active' => true,
            ]);

            $this->assertDatabaseHas('locations', ['code' => 'WH-HN-01']);
            $this->assertDatabaseHas('locations', ['code' => 'WH-HCM-01']);

            // 2. Create Product and Variant
            $product = Product::create([
                'name' => 'Áo Thun Basic',
                'slug' => 'ao-thun-basic',
                'is_published' => true,
            ]);

            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'TSHIRT-BLK-L',
                'price' => 199000,
                'stock_quantity' => 100,
            ]);

            // 3. Create Inventory Level
            $invLevel = InventoryLevel::create([
                'location_id' => $loc1->id,
                'variant_id' => $variant->id,
                'on_hand' => 100,
                'committed' => 10,
                'available' => 90,
                'incoming' => 50,
            ]);

            $this->assertDatabaseHas('inventory_levels', [
                'location_id' => $loc1->id,
                'variant_id' => $variant->id,
                'available' => 90,
            ]);

            // 4. Create Inventory Reservation
            $reservation = InventoryReservation::create([
                'checkout_id' => 'chk_test_123',
                'location_id' => $loc1->id,
                'variant_id' => $variant->id,
                'quantity' => 2,
                'status' => 'reserved',
                'expires_at' => now()->addMinutes(15),
            ]);

            $this->assertDatabaseHas('inventory_reservations', [
                'checkout_id' => 'chk_test_123',
                'status' => 'reserved',
            ]);

            // 5. Create Inventory Movement
            $movement = InventoryMovement::create([
                'location_id' => $loc1->id,
                'variant_id' => $variant->id,
                'quantity_delta' => -2,
                'balance_after' => 98,
                'action_type' => 'order_commit',
                'reference_type' => 'Order',
                'reference_id' => 'ORD-001',
            ]);

            $this->assertDatabaseHas('inventory_movements', [
                'action_type' => 'order_commit',
                'quantity_delta' => -2,
            ]);

            // 6. Create Stock Transfer & Item
            $transfer = StockTransfer::create([
                'transfer_number' => 'TRF-001',
                'from_location_id' => $loc1->id,
                'to_location_id' => $loc2->id,
                'status' => 'in_transit',
                'notes' => 'Chuyển hàng bổ sung kho HCM',
            ]);

            $transferItem = StockTransferItem::create([
                'stock_transfer_id' => $transfer->id,
                'variant_id' => $variant->id,
                'quantity_sent' => 20,
                'quantity_received' => 0,
            ]);

            $this->assertDatabaseHas('stock_transfers', ['transfer_number' => 'TRF-001']);
            $this->assertDatabaseHas('stock_transfer_items', [
                'stock_transfer_id' => $transfer->id,
                'quantity_sent' => 20,
            ]);

            // 7. Test Variant relations
            $this->assertCount(1, $variant->fresh()->inventoryLevels);
            $this->assertCount(1, $variant->fresh()->reservations);
            $this->assertCount(1, $variant->fresh()->movements);
        });
    }
}
