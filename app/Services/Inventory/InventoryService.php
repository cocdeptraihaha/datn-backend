<?php

namespace App\Services\Inventory;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class InventoryService
{
    public function adjustInventory(int $locationId, int $variantId, int $qty, string $type, ?string $reason = null)
    {
        if (! in_array($type, ['on_hand', 'committed'])) {
            throw new InvalidArgumentException("Invalid inventory adjustment type: {$type}");
        }

        return DB::transaction(function () use ($locationId, $variantId, $qty, $type, $reason) {
            $level = $this->lockedLevel($locationId, $variantId, 0);

            $level->$type += $qty;
            if ($level->on_hand < 0 || $level->committed < 0) {
                throw ValidationException::withMessages([
                    'qty' => 'Số lượng tồn kho và số lượng đã giữ không được âm.',
                ]);
            }

            $level->available = $level->on_hand - $level->committed;

            if ($level->available < 0) {
                throw ValidationException::withMessages([
                    'qty' => 'Không thể điều chỉnh vì số lượng tồn kho sẽ thấp hơn số lượng đã giữ cho đơn hàng.',
                ]);
            }

            $level->save();

            if ($type === 'on_hand') {
                $this->recordMovement($level, $qty, 'manual_adjustment', $reason ?? 'adjustment');
            }

            $this->syncVariantMirror($variantId);

            return $level->fresh();
        });
    }

    public function availableFor(int $variantId): int
    {
        return $this->availableForMany([$variantId])[$variantId];
    }

    /**
     * @param  array<int, int>  $variantIds
     * @return array<int, int>
     */
    public function availableForMany(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $managed = $this->managedAvailabilityForMany($variantIds);
        $legacyIds = array_diff($variantIds, array_keys($managed));
        $mirrors = ProductVariant::query()
            ->whereIn('id', $legacyIds)
            ->pluck('stock_quantity', 'id');

        $result = [];

        foreach ($variantIds as $id) {
            // A zero from managed levels is authoritative. Only a variant
            // with no inventory levels at all may use its legacy mirror.
            $result[$id] = $managed[$id] ?? max(0, (int) ($mirrors[$id] ?? 0));
        }

        return $result;
    }

    /**
     * Return a row even when every existing level is at an unavailable
     * location. Calculate the same free units as the reservation allocator.
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, int>
     */
    private function managedAvailabilityForMany(array $variantIds): array
    {
        return DB::table('inventory_levels')
            ->join('locations', 'locations.id', '=', 'inventory_levels.location_id')
            ->whereIn('inventory_levels.variant_id', $variantIds)
            ->selectRaw('inventory_levels.variant_id, SUM(CASE WHEN locations.is_active AND locations.is_fulfillment THEN inventory_levels.on_hand - inventory_levels.committed ELSE 0 END) AS sellable')
            ->groupBy('inventory_levels.variant_id')
            ->pluck('sellable', 'variant_id')
            ->map(fn ($quantity): int => max(0, (int) $quantity))
            ->all();
    }

    /**
     * Atomically commit `$quantity` units for one order line.
     *
     * Locks the level rows in location order and spreads the demand across
     * them, so the advertised availability is always allocatable and two
     * concurrent checkouts for the last unit cannot both succeed. One
     * reservation row is written per location that was used.
     *
     * @return array<int, InventoryReservation>
     *
     * @throws RuntimeException INSUFFICIENT_AVAILABLE when the total is short.
     */
    public function reserve(int $variantId, int $quantity, string $checkoutId): array
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Reservation quantity must be positive.');
        }

        return DB::transaction(function () use ($variantId, $quantity, $checkoutId) {
            return $this->allocateReservation($variantId, $quantity, $checkoutId, false);
        });
    }

    public function releaseForOrder(Order $order): int
    {
        return DB::transaction(function () use ($order) {
            $reservations = $this->pendingOrderReservations($order);

            if ($reservations->isEmpty()) {
                return 0;
            }

            foreach ($reservations as $reservation) {
                $this->releaseReservation($reservation);
                $this->syncVariantMirror((int) $reservation->variant_id);
            }

            return $reservations->count();
        });
    }

    public function dispatchForOrder(Order $order): int
    {
        return DB::transaction(function () use ($order) {
            $reservations = $this->pendingOrderReservations($order);

            if ($reservations->isEmpty()) {
                return 0;
            }

            foreach ($reservations as $reservation) {
                $variantId = (int) $reservation->variant_id;
                $quantity = (int) $reservation->quantity;
                $level = $this->commitReservation($reservation, $variantId, $quantity);
                $this->recordMovement($level, -$quantity, 'order_fulfill');
                $this->syncVariantMirror($variantId);
            }

            return $reservations->count();
        });
    }

    public function restock(int $variantId, int $quantity, ?int $locationId = null): void
    {
        DB::transaction(function () use ($variantId, $quantity, $locationId) {
            $locationId ??= $this->defaultLocationId();
            $level = $this->increaseOnHandAtLocation($locationId, $variantId, $quantity);

            $this->recordMovement($level, $quantity, 'return_restock');
            $this->syncVariantMirror($variantId);
        });
    }

    private function increaseOnHandAtLocation(int $locationId, int $variantId, int $quantity): InventoryLevel
    {
        $level = $this->lockedLevel($locationId, $variantId, 0);
        $level->on_hand += $quantity;
        $level->available = $level->on_hand - $level->committed;
        $level->save();

        return $level;
    }

    /**
     * @return Collection<int, InventoryReservation>
     */
    private function pendingOrderReservations(Order $order): Collection
    {
        $reservations = $this->pendingReservationsFor($order);

        if ($reservations->isNotEmpty()) {
            $this->assertReservationMatchesOrder($order, $reservations);
        }

        return $reservations;
    }

    /**
     * Reserve units for an approved exchange request. The hold key is the
     * after-sale request hold and never expires automatically.
     *
     * @return array<int, InventoryReservation>
     */
    public function reserveAfterSale(int $variantId, int $quantity, string $holdKey): array
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Reservation quantity must be positive.');
        }

        return DB::transaction(function () use ($variantId, $quantity, $holdKey) {
            if (InventoryReservation::query()
                ->where('checkout_id', $holdKey)
                ->where('status', 'reserved')
                ->exists()) {
                throw new RuntimeException('ALREADY_RESERVED');
            }

            return $this->allocateReservation($variantId, $quantity, $holdKey, true);
        });
    }

    public function releaseAfterSale(string $holdKey): int
    {
        return DB::transaction(function () use ($holdKey) {
            $reservations = $this->lockedAfterSaleReservations($holdKey);

            if ($reservations->isEmpty()) {
                return 0;
            }

            $variants = [];

            foreach ($reservations as $reservation) {
                $this->releaseReservation($reservation);
                $variants[(int) $reservation->variant_id] = true;
            }

            foreach (array_keys($variants) as $variantId) {
                $this->syncVariantMirror((int) $variantId);
            }

            return $reservations->count();
        });
    }

    public function commitAfterSale(string $holdKey, ?int $requestId = null): int
    {
        return DB::transaction(function () use ($holdKey, $requestId) {
            $reservations = $this->lockedAfterSaleReservations($holdKey);

            if ($reservations->isEmpty()) {
                throw new RuntimeException('RESERVATION_MISSING');
            }

            $variants = [];

            foreach ($reservations as $reservation) {
                $quantity = (int) $reservation->quantity;
                $variantId = (int) $reservation->variant_id;
                $level = $this->commitReservation($reservation, $variantId, $quantity);
                $this->recordMovement(
                    $level,
                    -$quantity,
                    'after_sale_exchange_ship',
                    null,
                    'after_sale_request',
                    $requestId === null ? null : (string) $requestId,
                );
                $variants[$variantId] = true;
            }

            foreach (array_keys($variants) as $variantId) {
                $this->syncVariantMirror((int) $variantId);
            }

            return $reservations->count();
        });
    }

    public function restockForAfterSale(int $variantId, int $quantity, int $requestId, ?int $actorId = null): void
    {
        if ($quantity < 1) {
            return;
        }

        DB::transaction(function () use ($variantId, $quantity, $requestId, $actorId) {
            $locationId = $this->defaultLocationId();
            $level = $this->increaseOnHandAtLocation($locationId, $variantId, $quantity);

            $this->recordMovement(
                $level,
                $quantity,
                'after_sale_restock',
                null,
                'after_sale_request',
                (string) $requestId,
                $actorId,
            );
            $this->syncVariantMirror($variantId);
        });
    }

    public function syncVariantMirror(int $variantId): void
    {
        $this->syncVariantMirrors([$variantId]);
    }

    /**
     * Refresh known managed variants, including variants whose last level
     * was just removed. Never use a former mirror to resurrect stock.
     *
     * @param  array<int, int>  $variantIds
     */
    public function syncVariantMirrors(array $variantIds): void
    {
        foreach (array_chunk(array_values(array_unique($variantIds)), 200) as $chunk) {
            $managed = $this->managedAvailabilityForMany($chunk);

            foreach ($chunk as $variantId) {
                ProductVariant::query()
                    ->whereKey($variantId)
                    ->update(['stock_quantity' => $managed[$variantId] ?? 0]);
            }
        }
    }

    /**
     * Additive, idempotent backfill of legacy `stock_quantity` into levels.
     *
     * Only variants with no level at all are touched, and only with their own
     * current balance, so an already-managed shop is never inflated.
     *
     * @return array{created: int, ambiguous: array<int, array<string, int>>, drift: array<int, array<string, int>>, location_id: int}
     */
    public function backfillLegacyStock(bool $apply = false): array
    {
        $locationId = $this->defaultLocationId();

        $variants = ProductVariant::query()->orderBy('id')->get(['id', 'stock_quantity']);
        $levels = InventoryLevel::query()->get()->groupBy('variant_id');
        $managed = $this->managedAvailabilityForMany($variants->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $created = 0;
        $ambiguous = [];
        $drift = [];

        foreach ($variants as $variant) {
            $rows = $levels->get($variant->id);

            if ($rows === null || $rows->isEmpty()) {
                if ($apply) {
                    DB::transaction(function () use ($variant, $locationId) {
                        $lockedVariant = ProductVariant::query()->whereKey($variant->id)->lockForUpdate()->firstOrFail();

                        if (InventoryLevel::query()->where('variant_id', $lockedVariant->id)->exists()) {
                            return;
                        }

                        $level = $this->lockedLevel($locationId, $lockedVariant->id, max(0, (int) $lockedVariant->stock_quantity));
                        $this->recordMovement($level, $level->on_hand, 'backfill', 'legacy_stock_quantity');
                    });
                }
                $created++;

                continue;
            }

            if ($rows->count() > 1) {
                $ambiguous[$variant->id] = [
                    'levels' => $rows->count(),
                    'on_hand' => (int) $rows->sum('on_hand'),
                    'stock_quantity' => (int) $variant->stock_quantity,
                ];

                continue;
            }

            $available = $managed[$variant->id] ?? 0;

            if ($available !== (int) $variant->stock_quantity) {
                $drift[$variant->id] = [
                    'available' => $available,
                    'stock_quantity' => (int) $variant->stock_quantity,
                ];
            }
        }

        return [
            'created' => $created,
            'ambiguous' => $ambiguous,
            'drift' => $drift,
            'location_id' => $locationId,
        ];
    }

    public function defaultLocationId(): int
    {
        $location = Location::query()->where('is_default', true)->where('is_active', true)->where('is_fulfillment', true)->orderBy('id')->first()
            ?? Location::query()->where('is_active', true)->where('is_fulfillment', true)->orderBy('id')->first();

        if ($location !== null) {
            return (int) $location->id;
        }

        return $this->createDefaultLocation();
    }

    private function createDefaultLocation(): int
    {
        $code = 'default';
        $suffix = 0;

        while (Location::query()->where('code', $code)->exists()) {
            $suffix++;
            $code = 'default-'.$suffix;
        }

        DB::table('locations')->insertOrIgnore([
            'name' => 'Kho mặc định',
            'code' => $code,
            'is_fulfillment' => true,
            'is_default' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) Location::query()->where('code', $code)->value('id');
    }

    public function restoreLegacyStock(Order $order): void
    {
        DB::transaction(function () use ($order) {
            foreach ($order->items as $item) {
                if (! $item->variant_id) {
                    continue;
                }

                $variantId = (int) $item->variant_id;
                $locationId = $this->defaultLocationId();

                $this->ensureBaseLevelExists($variantId);
                $level = $this->lockedLevel($locationId, $variantId, 0);
                $level->on_hand += (int) $item->quantity;
                $level->available = $level->on_hand - $level->committed;
                $level->save();

                $this->recordMovement($level, (int) $item->quantity, 'order_cancel_restore');
                $this->syncVariantMirror($variantId);
            }
        });
    }

    public function hasReservationHistory(Order $order): bool
    {
        return InventoryReservation::query()
            ->where('checkout_id', (string) $order->order_number)
            ->exists();
    }

    /**
     * @return Collection<int, InventoryReservation>
     */
    private function pendingReservationsFor(Order $order): Collection
    {
        return InventoryReservation::query()
            ->where('checkout_id', (string) $order->order_number)
            ->where('status', 'reserved')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, InventoryReservation>  $reservations
     */
    private function assertReservationMatchesOrder(Order $order, Collection $reservations): void
    {
        $expected = $order->items
            ->filter(fn ($item): bool => (bool) $item->variant_id)
            ->groupBy('variant_id')
            ->map(fn (Collection $items): int => (int) $items->sum('quantity'));

        $actual = $reservations->groupBy('variant_id')
            ->map(fn (Collection $rows): int => (int) $rows->sum('quantity'));

        if ($expected->sortKeys()->toArray() !== $actual->sortKeys()->toArray()) {
            throw new RuntimeException('RESERVATION_MISMATCH');
        }
    }

    private function ensureBaseLevelExists(int $variantId): void
    {
        if (InventoryLevel::query()->where('variant_id', $variantId)->exists()) {
            return;
        }

        // Serialize first-time materialization of legacy stock. Other
        // managed variants keep their usual per-level reservation locks.
        $variant = ProductVariant::query()->whereKey($variantId)->lockForUpdate()->firstOrFail();

        if ($variant->inventoryLevels()->exists()) {
            return;
        }

        $this->insertLevel($this->defaultLocationId(), $variantId, max(0, (int) $variant->stock_quantity));
    }

    private function lockedLevel(int $locationId, int $variantId, int $onHand): InventoryLevel
    {
        $this->insertLevel($locationId, $variantId, $onHand);

        return InventoryLevel::query()
            ->where('location_id', $locationId)
            ->where('variant_id', $variantId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function insertLevel(int $locationId, int $variantId, int $onHand): void
    {
        DB::table('inventory_levels')->insertOrIgnore([
            'location_id' => $locationId,
            'variant_id' => $variantId,
            'on_hand' => $onHand,
            'committed' => 0,
            'available' => $onHand,
            'incoming' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function recordMovement(
        InventoryLevel $level,
        int $delta,
        string $actionType,
        ?string $reason = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?int $createdBy = null,
    ): void {
        InventoryMovement::create([
            'location_id' => $level->location_id,
            'variant_id' => $level->variant_id,
            'quantity_delta' => $delta,
            'balance_after' => $level->on_hand,
            'action_type' => $actionType,
            'reference_type' => $referenceType ?? $reason ?? $actionType,
            'reference_id' => $referenceId,
            'created_by' => $createdBy ?? auth()->id() ?? null,
        ]);
    }

    /**
     * @return Collection<int, int>
     */
    private function activeLocationIds(): Collection
    {
        // Hold a shared lock while allocating so a warehouse cannot be
        // disabled halfway through an order's reservation.
        return Location::query()
            ->where('is_active', true)
            ->where('is_fulfillment', true)
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id');
    }

    private function allocateReservation(int $variantId, int $quantity, string $checkoutId, bool $afterSale): array
    {
        $this->ensureBaseLevelExists($variantId);

        $levels = InventoryLevel::query()
            ->where('variant_id', $variantId)
            ->whereIn('location_id', $this->activeLocationIds())
            ->orderBy('location_id')
            ->lockForUpdate()
            ->get();

        $available = (int) $levels->sum(fn (InventoryLevel $level): int => $level->on_hand - $level->committed);

        if ($available < $quantity) {
            throw new RuntimeException('INSUFFICIENT_AVAILABLE');
        }

        $remaining = $quantity;
        $reservations = [];

        foreach ($levels as $level) {
            if ($remaining === 0) {
                break;
            }

            $free = $level->on_hand - $level->committed;

            if ($free <= 0) {
                continue;
            }

            $take = min($free, $remaining);

            $level->committed += $take;
            $level->available = $level->on_hand - $level->committed;
            $level->save();

            $reservations[] = InventoryReservation::create([
                'checkout_id' => $checkoutId,
                'location_id' => $level->location_id,
                'variant_id' => $variantId,
                'quantity' => $take,
                'status' => 'reserved',
                'expires_at' => $afterSale ? now()->addYears(10) : now()->addDay(),
            ]);

            $remaining -= $take;
        }

        if ($remaining !== 0) {
            throw new RuntimeException('INSUFFICIENT_AVAILABLE');
        }

        $this->syncVariantMirror($variantId);

        return $reservations;
    }

    private function releaseReservation(InventoryReservation $reservation): void
    {
        $level = $this->lockedLevel((int) $reservation->location_id, (int) $reservation->variant_id, 0);
        $released = min((int) $reservation->quantity, $level->committed);
        $level->committed -= $released;
        $level->available = $level->on_hand - $level->committed;
        $level->save();

        $reservation->update(['status' => 'released']);
    }

    private function commitReservation(InventoryReservation $reservation, int $variantId, int $quantity): InventoryLevel
    {
        $level = $this->lockedLevel((int) $reservation->location_id, $variantId, 0);

        $level->committed -= min($quantity, $level->committed);
        $level->on_hand -= $quantity;
        $level->available = $level->on_hand - $level->committed;
        $level->save();

        $reservation->update(['status' => 'committed']);

        return $level;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, InventoryReservation>
     */
    private function lockedAfterSaleReservations(string $holdKey): \Illuminate\Database\Eloquent\Collection
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, InventoryReservation> $reservations */
        $reservations = InventoryReservation::query()
            ->where('checkout_id', $holdKey)
            ->where('status', 'reserved')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $reservations;
    }
}
