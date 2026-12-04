<?php

namespace App\Services;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The single write path for tenant inventory.
 *
 * Truth: `inventory_levels` (on_hand minus committed = available) at active
 * fulfilment locations. `product_variants.stock_quantity` is kept as a
 * compatibility mirror of total available so storefront, cart and legacy
 * consumers all read the same number. Every mutation writes a movement row.
 *
 * Reservations are order-scoped: `checkout_id` is the order number, and each
 * row remembers the exact location that was locked. Release/dispatch therefore
 * never guess a location and never touch another order's reservation.
 */
class InventoryService
{
    /**
     * Adjust a level explicitly (admin action). Creates a zero level at the
     * requested location; legacy balances are moved by `backfillLegacyStock` or
     * by the first reservation, never implicitly here.
     */
    public function adjustInventory(int $locationId, int $variantId, int $qty, string $type, ?string $reason = null)
    {
        if (! in_array($type, ['on_hand', 'committed'])) {
            throw new InvalidArgumentException("Invalid inventory adjustment type: {$type}");
        }

        return DB::transaction(function () use ($locationId, $variantId, $qty, $type, $reason) {
            $level = $this->lockedLevel($locationId, $variantId, 0);

            $level->$type += $qty;
            $level->available = $level->on_hand - $level->committed;
            $level->save();

            if ($type === 'on_hand') {
                $this->recordMovement($level, $qty, 'manual_adjustment', $reason ?? 'adjustment');
            }

            $this->syncVariantMirror($variantId);

            return $level->fresh();
        });
    }

    /**
     * Available units shown to the storefront, cart and merchant.
     *
     * This equals what `reserve()` can actually allocate, because reserving
     * spreads across the same active locations. A variant with no level yet
     * falls back to the compatibility mirror (pre-backfill shops).
     */
    public function availableFor(int $variantId): int
    {
        $levels = $this->activeLevels($variantId);

        if ($levels->isEmpty()) {
            return max(0, (int) (ProductVariant::query()->whereKey($variantId)->value('stock_quantity') ?? 0));
        }

        return max(0, (int) $levels->sum('available'));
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

        $levels = InventoryLevel::query()
            ->whereIn('variant_id', $variantIds)
            ->whereIn('location_id', $this->activeLocationIds())
            ->get()
            ->groupBy('variant_id');

        $mirrors = ProductVariant::query()
            ->whereIn('id', $variantIds)
            ->pluck('stock_quantity', 'id');

        $result = [];

        foreach ($variantIds as $id) {
            $rows = $levels->get($id);
            $result[$id] = $rows === null || $rows->isEmpty()
                ? max(0, (int) ($mirrors[$id] ?? 0))
                : max(0, (int) $rows->sum('available'));
        }

        return $result;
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
                    'expires_at' => now()->addDay(),
                ]);

                $remaining -= $take;
            }

            if ($remaining !== 0) {
                throw new RuntimeException('INSUFFICIENT_AVAILABLE');
            }

            $this->syncVariantMirror($variantId);

            return $reservations;
        });
    }

    /**
     * Cancel path: give reserved units back at the exact locations that hold
     * them. Only this order's reservations transition, and only once.
     */
    public function releaseForOrder(Order $order): int
    {
        return DB::transaction(function () use ($order) {
            $reservations = $this->pendingReservationsFor($order);

            if ($reservations->isEmpty()) {
                return 0;
            }

            $this->assertReservationMatchesOrder($order, $reservations);

            foreach ($reservations as $reservation) {
                $level = $this->lockedLevel((int) $reservation->location_id, (int) $reservation->variant_id, 0);
                $released = min((int) $reservation->quantity, $level->committed);
                $level->committed -= $released;
                $level->available = $level->on_hand - $level->committed;
                $level->save();

                $reservation->update(['status' => 'released']);
                $this->syncVariantMirror((int) $reservation->variant_id);
            }

            return $reservations->count();
        });
    }

    /**
     * Dispatch path: reserved physical stock leaves the original location.
     */
    public function dispatchForOrder(Order $order): int
    {
        return DB::transaction(function () use ($order) {
            $reservations = $this->pendingReservationsFor($order);

            if ($reservations->isEmpty()) {
                return 0;
            }

            $this->assertReservationMatchesOrder($order, $reservations);

            foreach ($reservations as $reservation) {
                $variantId = (int) $reservation->variant_id;
                $quantity = (int) $reservation->quantity;
                $level = $this->lockedLevel((int) $reservation->location_id, $variantId, 0);

                $level->committed -= min($quantity, $level->committed);
                $level->on_hand -= $quantity;
                $level->available = $level->on_hand - $level->committed;
                $level->save();

                $reservation->update(['status' => 'committed']);
                $this->recordMovement($level, -$quantity, 'order_fulfill');
                $this->syncVariantMirror($variantId);
            }

            return $reservations->count();
        });
    }

    /**
     * Receive returned physical units back into stock.
     */
    public function restock(int $variantId, int $quantity, ?int $locationId = null): void
    {
        DB::transaction(function () use ($variantId, $quantity, $locationId) {
            $locationId ??= $this->defaultLocationId();
            $level = $this->lockedLevel($locationId, $variantId, 0);

            $level->on_hand += $quantity;
            $level->available = $level->on_hand - $level->committed;
            $level->save();

            $this->recordMovement($level, $quantity, 'return_restock');
            $this->syncVariantMirror($variantId);
        });
    }

    /**
     * Recompute `product_variants.stock_quantity` from the active levels.
     */
    public function syncVariantMirror(int $variantId): void
    {
        $levels = $this->activeLevels($variantId);

        if ($levels->isEmpty()) {
            return;
        }

        ProductVariant::query()
            ->whereKey($variantId)
            ->update(['stock_quantity' => max(0, (int) $levels->sum('available'))]);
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
        $levels = InventoryLevel::query()
            ->whereIn('location_id', $this->activeLocationIds())
            ->get()
            ->groupBy('variant_id');

        $created = 0;
        $ambiguous = [];
        $drift = [];

        foreach ($variants as $variant) {
            $rows = $levels->get($variant->id);

            if ($rows === null || $rows->isEmpty()) {
                if ($apply) {
                    DB::transaction(function () use ($variant, $locationId) {
                        $level = $this->lockedLevel($locationId, $variant->id, max(0, (int) $variant->stock_quantity));

                        if ($level->on_hand === 0 && $level->committed === 0) {
                            $level->on_hand = max(0, (int) $variant->stock_quantity);
                            $level->available = $level->on_hand;
                            $level->save();
                            $this->recordMovement($level, $level->on_hand, 'backfill', 'legacy_stock_quantity');
                        }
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

            $available = (int) $rows->sum('available');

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

    /**
     * Resolve the location that should receive stock for a variant.
     *
     * Freshly provisioned and older shops can have no fulfilment location at
     * all. Rather than blocking checkout with a fake "out of stock", create one
     * active default location idempotently. Deliberately inactive locations are
     * left untouched (never reactivated) and a new active one is added beside
     * them.
     */
    public function defaultLocationId(): int
    {
        $location = Location::query()->where('is_default', true)->where('is_active', true)->orderBy('id')->first()
            ?? Location::query()->where('is_active', true)->where('is_fulfillment', true)->orderBy('id')->first();

        if ($location !== null) {
            return (int) $location->id;
        }

        return $this->createDefaultLocation();
    }

    /**
     * Idempotent creation of the fallback fulfilment location.
     *
     * Uses INSERT ... ON CONFLICT DO NOTHING against the unique `code` column so
     * a concurrent checkout never aborts the surrounding transaction.
     */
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

    /**
     * Legacy order created before reservations: nothing was committed, so a
     * cancellation re-adds the physical units at the default location.
     */
    public function restoreLegacyStock(Order $order): void
    {
        DB::transaction(function () use ($order) {
            foreach ($order->items as $item) {
                if (! $item->variant_id) {
                    continue;
                }

                $variantId = (int) $item->variant_id;
                $locationId = $this->defaultLocationId();

                // Legacy orders predate levels, and their units were taken out of
                // the `stock_quantity` mirror by the old checkout. Seed the level
                // from that surviving balance before adding the returned units,
                // otherwise the mirror would be clobbered instead of restored.
                $mirror = max(0, (int) (ProductVariant::query()->whereKey($variantId)->value('stock_quantity') ?? 0));
                $this->insertLevel($locationId, $variantId, $mirror);

                $level = $this->lockedLevel($locationId, $variantId, $mirror);
                $level->on_hand += (int) $item->quantity;
                $level->available = $level->on_hand - $level->committed;
                $level->save();

                $this->recordMovement($level, (int) $item->quantity, 'order_cancel_restore');
                $this->syncVariantMirror($variantId);
            }
        });
    }

    /**
     * True when this order (by its checkout id) ever created reservations.
     *
     * A dispatched order already consumed physical stock, so cancelling it must
     * not fall back to the legacy "re-add to mirror" path (which would inflate
     * stock for goods still in transit).
     */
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

    /**
     * Create the first level for a variant once, from its compatibility mirror.
     * Uses INSERT ... ON CONFLICT DO NOTHING so a racing insert never leaves the
     * surrounding transaction aborted (PostgreSQL).
     */
    private function ensureBaseLevelExists(int $variantId): void
    {
        if (InventoryLevel::query()->where('variant_id', $variantId)->exists()) {
            return;
        }

        $mirror = max(0, (int) (ProductVariant::query()->whereKey($variantId)->value('stock_quantity') ?? 0));

        $this->insertLevel($this->defaultLocationId(), $variantId, $mirror);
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

    private function recordMovement(InventoryLevel $level, int $delta, string $actionType, ?string $reason = null): void
    {
        InventoryMovement::create([
            'location_id' => $level->location_id,
            'variant_id' => $level->variant_id,
            'quantity_delta' => $delta,
            'balance_after' => $level->on_hand,
            'action_type' => $actionType,
            'reference_type' => $reason ?? $actionType,
            'reference_id' => null,
            'created_by' => auth()->id() ?? null,
        ]);
    }

    /**
     * @return Collection<int, InventoryLevel>
     */
    private function activeLevels(int $variantId): Collection
    {
        return InventoryLevel::query()
            ->where('variant_id', $variantId)
            ->whereIn('location_id', $this->activeLocationIds())
            ->get();
    }

    /**
     * @return Collection<int, int>
     */
    private function activeLocationIds(): Collection
    {
        return Location::query()
            ->where('is_active', true)
            ->where('is_fulfillment', true)
            ->pluck('id');
    }
}
