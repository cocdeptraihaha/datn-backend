<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Support\Facades\Cache;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper as BaseDatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\Tenant;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Exceptions\TenantDatabaseDoesNotExistException;

/**
 * Same as Stancl's bootstrapper, but the local-only `databaseExists()` debug
 * check is cached per tenant (config `tenancy.schema_check`):
 *
 *   cached  (default) verify once, then skip for 30 minutes
 *   always            verify on every request (old debugging behaviour)
 *   never             skip the check entirely
 *
 * Outside the `local` environment the check is skipped, matching Stancl.
 */
class DatabaseTenancyBootstrapper extends BaseDatabaseTenancyBootstrapper
{
    public function bootstrap(Tenant $tenant)
    {
        if (! $this->shouldVerify($tenant)) {
            $this->database->connectToTenant($tenant);

            return;
        }

        /** @var TenantWithDatabase $tenant */
        $database = $tenant->database()->getName();

        if (! $tenant->database()->manager()->databaseExists($database)) {
            throw new TenantDatabaseDoesNotExistException($database);
        }

        Cache::put($this->cacheKey($tenant), true, now()->addMinutes(30));

        $this->database->connectToTenant($tenant);
    }

    protected function shouldVerify(Tenant $tenant): bool
    {
        if (! app()->environment('local')) {
            return false;
        }

        return match ((string) config('tenancy.database.schema_check', 'cached')) {
            'always' => true,
            'never' => false,
            default => ! Cache::has($this->cacheKey($tenant)),
        };
    }

    protected function cacheKey(Tenant $tenant): string
    {
        return 'tenancy_schema_ok:'.$tenant->getTenantKey();
    }
}
