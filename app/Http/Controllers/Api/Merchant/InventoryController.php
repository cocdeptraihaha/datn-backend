<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AdjustInventoryRequest;
use App\Http\Requests\Tenant\ListInventoryLevelsRequest;
use App\Http\Requests\Tenant\ListInventoryMovementsRequest;
use App\Http\Resources\InventoryLevelResource;
use App\Http\Resources\InventoryMovementResource;
use App\Http\Resources\LocationResource;
use App\Http\Responses\ApiResponse;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Services\Inventory\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class InventoryController extends Controller
{
    protected InventoryService $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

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

    public function movements(ListInventoryMovementsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        // The existing merchant middleware has initialized the selected tenant.
        // Only project movement fields and catalog/location summaries, not actors' data.
        $query = InventoryMovement::query()
            ->select(['id', 'location_id', 'variant_id', 'quantity_delta', 'balance_after', 'action_type', 'reference_type', 'reference_id', 'created_at'])
            ->with(['location:id,name', 'variant:id,sku,product_id', 'variant.product:id,name']);

        foreach (['location_id', 'variant_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if (isset($filters['product_id'])) {
            $query->whereHas('variant', fn (Builder $variant) => $variant->where('product_id', $filters['product_id']));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            // Bound and parameterize the term; escape LIKE metacharacters as literal text.
            $like = '%'.strtr(Str::lower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereHas('variant', function (Builder $variant) use ($like): void {
                $variant->where(function (Builder $match) use ($like): void {
                    $match->whereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereHas('product', fn (Builder $product) => $product->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]));
                });
            });
        }

        if (isset($filters['action_type'])) {
            if ($filters['action_type'] === 'other') {
                $query->whereNotIn('action_type', InventoryMovement::ACTION_TYPES);
            } else {
                $query->where('action_type', $filters['action_type']);
            }
        }

        // Date-only filters represent inclusive Vietnam calendar days, against
        // timestamps stored in the application's timezone (UTC).
        $timezone = ListInventoryMovementsRequest::FILTER_TIMEZONE;
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['to'], $timezone)->startOfDay()->addDay()->utc());
        }

        return ApiResponse::paginated(
            $query->orderByDesc('created_at')->orderByDesc('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->through(fn (InventoryMovement $movement) => InventoryMovementResource::make($movement)->resolve()),
        )->header('Cache-Control', 'no-store');
    }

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

        if (! empty($validated['low_stock'])) {
            $query->lowStock();
        }

        return ApiResponse::paginated(
            $query->orderBy('id')->paginate((int) $request->get('per_page', 15))
                ->through(fn (InventoryLevel $level) => InventoryLevelResource::make($level)->resolve()),
            ['locations' => LocationResource::collection(Location::orderBy('name')->get())->resolve()],
        );
    }
}
