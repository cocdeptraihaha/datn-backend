<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\InventoryLevel;
use App\Services\InventoryService;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    protected InventoryService $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    /**
     * Adjust inventory level manually.
     */
    public function adjust(Request $request)
    {
        $validated = $request->validate([
            'location_id' => 'required|integer|exists:locations,id',
            'variant_id' => 'required|integer|exists:product_variants,id',
            'qty' => 'required|integer',
            'type' => 'required|string|in:on_hand,committed',
            'reason' => 'nullable|string|max:255',
        ]);

        $level = $this->inventoryService->adjustInventory(
            $validated['location_id'],
            $validated['variant_id'],
            $validated['qty'],
            $validated['type'],
            $validated['reason'] ?? 'manual_adjustment'
        );

        return response()->json([
            'message' => 'Inventory adjusted successfully.',
            'data' => $level,
        ]);
    }

    /**
     * Get current inventory levels.
     */
    public function levels(Request $request)
    {
        $validated = $request->validate([
            'location_id' => 'nullable|integer',
            'variant_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = InventoryLevel::query()->with(['location', 'variant']);

        if (!empty($validated['location_id'])) {
            $query->where('location_id', $validated['location_id']);
        }

        if (!empty($validated['variant_id'])) {
            $query->where('variant_id', $validated['variant_id']);
        }

        // Pagination for levels
        $levels = $query->paginate($request->get('per_page', 15));

        return response()->json($levels);
    }
}
