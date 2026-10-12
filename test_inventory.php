<?php
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;

DB::transaction(function() {
    // Attempt to get or create basic requirements
    $location = Location::firstOrCreate(['name' => 'Tinker Test Location'], [
        'type' => 'warehouse',
        'status' => 'active',
        'is_default' => 0,
        'created_by' => 1, // assuming user 1 exists or not constrained
    ]);

    // Ensure a basic product exists to link variant
    $product = Product::firstOrCreate(['title' => 'Tinker Test Product'], [
        'status' => 'active',
        'created_by' => 1
    ]);

    $variant = ProductVariant::firstOrCreate(
        ['product_id' => $product->id, 'sku' => 'TINKER-SKU-001'],
        [
            'title' => 'Test Variant',
            'price' => 150000,
            'created_by' => 1
        ]
    );

    $service = app(InventoryService::class);
    $adjustment = $service->adjustInventory($location->id, $variant->id, 25, 'on_hand', 'Tinker Test Adjustment');

    $level = \App\Models\InventoryLevel::where('location_id', $location->id)
        ->where('variant_id', $variant->id)->first();

    echo "--- ADJUSTMENT HISTORY ---\n";
    print_r($adjustment->toArray());
    echo "\n--- INVENTORY LEVEL ---\n";
    print_r($level->toArray());
    
    // Rollback so we don't pollute DB during testing
    DB::rollBack();
});
