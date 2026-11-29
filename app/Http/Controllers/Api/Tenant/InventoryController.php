<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AdjustInventoryRequest;
use App\Http\Requests\Tenant\ListInventoryLevelsRequest;
use App\Http\Resources\InventoryLevelResource;
use App\Http\Resources\LocationResource;
use App\Http\Responses\ApiResponse;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;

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
    public function adjust(AdjustInventoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $level = $this->inventoryService->adjustInventory(
            $validated['location_id'],
            $validated['variant_id'],
            $validated['qty'],
            $validated['type'],
            $validated['reason'] ?? 'manual_adjustment'
        );

        return ApiResponse::entity(
            InventoryLevelResource::make($level),
            'Inventory adjusted successfully.',
        );
    }

    /**
     * Get current inventory levels.
     */
    public function levels(ListInventoryLevelsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = InventoryLevel::query()->with(['location', 'variant']);

        if (! empty($validated['location_id'])) {
            $query->where('location_id', $validated['location_id']);
        }

        if (! empty($validated['variant_id'])) {
            $query->where('variant_id', $validated['variant_id']);
        }

        return ApiResponse::paginated(
            $query->paginate((int) $request->get('per_page', 15))
                ->through(fn (InventoryLevel $level) => InventoryLevelResource::make($level)->resolve()),
            // FE cần danh sách kho cho dropdown lọc; đặt trong `meta` để không
            // trộn dữ liệu phân trang.
            ['locations' => LocationResource::collection(Location::orderBy('name')->get())->resolve()],
        );
    }
}
