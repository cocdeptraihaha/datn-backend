<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardCache
{
    public static function key(): string
    {
        return 'tenant_'.tenant('id').'_dashboard_kpis_v5';
    }

    public static function forget(): void
    {
        if (tenant('id') === null) {
            return;
        }

        Cache::forget(self::key());
    }

    public static function forgetAfterCommit(): void
    {
        $connection = DB::connection();

        $connection->afterCommit(fn () => self::forget());

        if ($connection->transactionLevel() === 0) {
            self::forget();
        }
    }
}
