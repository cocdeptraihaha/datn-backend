<?php

namespace App\Services;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryService
{
    /**
     * Adjust inventory level for a variant at a location.
     */
    public function adjustInventory(int $locationId, int $variantId, int $qty, string $type, ?string $reason = null)
    {
        if (! in_array($type, ['on_hand', 'committed'])) {
            throw new InvalidArgumentException("Invalid inventory adjustment type: {$type}");
        }

        return DB::transaction(function () use ($locationId, $variantId, $qty, $type, $reason) {
            // Get or create the inventory level, lock for update
            $level = InventoryLevel::firstOrCreate(
                ['location_id' => $locationId, 'variant_id' => $variantId],
                ['on_hand' => 0, 'committed' => 0, 'available' => 0, 'incoming' => 0]
            );

            // Lock the row
            $level = InventoryLevel::where('id', $level->id)->lockForUpdate()->first();

            // Store previous on_hand balance for movement log (usually we track on_hand balance)
            $previousBalance = $level->on_hand;

            // Update the requested type
            $level->$type += $qty;

            // Recalculate available: available = on_hand - committed
            $level->available = $level->on_hand - $level->committed;
            $level->save();

            // Record movement if on_hand changed (or could log all changes depending on business logic, but movement usually implies physical)
            if ($type === 'on_hand') {
                InventoryMovement::create([
                    'location_id' => $locationId,
                    'variant_id' => $variantId,
                    'quantity_delta' => $qty,
                    'balance_after' => $level->on_hand,
                    'action_type' => 'manual_adjustment',
                    'reference_type' => $reason ?? 'adjustment',
                    'reference_id' => null,
                    'created_by' => auth()->id() ?? null,
                ]);
            }

            return $level;
        });
    }
}
