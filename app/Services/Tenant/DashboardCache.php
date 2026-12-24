<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardCache
{
    /**
     * Tenant- and filter-scoped cache key. A per-tenant version token lets
     * forget() invalidate every range/grouping variant at once.
     *
     * @param  array<string, string>  $filters
     */
    public static function key(array $filters = []): string
    {
        $version = self::version();
        $hash = md5((string) json_encode($filters));

        return 'tenant_'.tenant('id').'_dashboard_kpis_v6_'.$version.'_'.$hash;
    }

    public static function forget(): void
    {
        if (tenant('id') === null) {
            return;
        }

        Cache::forever(self::versionKey(), self::version() + 1);
    }

    public static function forgetAfterCommit(): void
    {
        $connection = DB::connection();

        $connection->afterCommit(fn () => self::forget());

        if ($connection->transactionLevel() === 0) {
            self::forget();
        }
    }

    private static function version(): int
    {
        $version = Cache::get(self::versionKey());

        return is_numeric($version) ? (int) $version : 1;
    }

    private static function versionKey(): string
    {
        return 'tenant_'.tenant('id').'_dashboard_kpis_version';
    }
}
