<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreLocationRequest;
use App\Http\Requests\Tenant\UpdateLocationRequest;
use App\Http\Resources\LocationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Location;
use App\Services\Inventory\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocationController extends Controller
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection(LocationResource::collection(Location::all())->resolve());
    }

    public function store(StoreLocationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if (! empty($validated['is_default'])) {
            Location::query()->update(['is_default' => false]);
        }

        $location = Location::create($validated);

        return ApiResponse::item(LocationResource::make($location));
    }

    public function show(Location $location): JsonResponse
    {
        return ApiResponse::item(LocationResource::make($location));
    }

    public function update(UpdateLocationRequest $request, Location $location): JsonResponse
    {
        $validated = $request->validated();

        $location = DB::transaction(function () use ($location, $validated) {
            $location = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if (! empty($validated['is_default'])) {
                Location::where('id', '!=', $location->id)->update(['is_default' => false]);
            }

            $location->fill($validated);
            $availabilityChanged = $location->isDirty(['is_active', 'is_fulfillment']);
            $location->save();

            if ($availabilityChanged) {
                $this->inventory->syncVariantMirrors($this->affectedVariants($location));
            }

            return $location;
        });

        return ApiResponse::item(LocationResource::make($location));
    }

    public function destroy(Location $location): Response
    {
        DB::transaction(function () use ($location) {
            $location = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($location->reservations()->where('status', 'reserved')->exists()) {
                throw ValidationException::withMessages([
                    'location' => 'Không thể xóa kho đang giữ tồn cho đơn hàng hoặc yêu cầu đổi hàng.',
                ]);
            }

            $variantIds = $this->affectedVariants($location);
            $location->delete();
            $this->inventory->syncVariantMirrors($variantIds);
        });

        return response()->noContent();
    }

    /**
     * @return array<int, int>
     */
    private function affectedVariants(Location $location): array
    {
        return $location->inventoryLevels()->distinct()->pluck('variant_id')
            ->map(fn ($id): int => (int) $id)->all();
    }
}
