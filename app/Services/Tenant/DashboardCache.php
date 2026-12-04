<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cache invalidation for the merchant dashboard.
 *
 * The dashboard caches for an hour, but its measures (COD pending remittance,
 * real receipt, booked/ delivered revenue) change the moment an order or money
 * event commits. Every authoritative write therefore forgets the key after its
 * transaction commits, so a merchant never sees a stale COD figure.
 */
class DashboardCache
{
    public static function key(): string
    {
        return 'tenant_'.tenant('id').'_dashboard_kpis_v4';
    }

    public static function forget(): void
    {
        if (tenant('id') === null) {
            return;
        }

        Cache::forget(self::key());
    }

    /**
     * Invalidate after the current (possibly inner) transaction commits, so the
     * cache is never cleared for a write that later rolls back.
     */
    public static function forgetAfterCommit(): void
    {
        $connection = DB::connection();

        $connection->afterCommit(fn () => self::forget());

        if ($connection->transactionLevel() === 0) {
            self::forget();
        }
    }
}
