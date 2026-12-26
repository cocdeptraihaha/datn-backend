<?php

namespace App\Services\Platform;

use App\Models\Media;
use App\Models\Plan;
use App\Models\Product;
use App\Models\StaffInvitation;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantResourceOverride;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class QuotaService
{
    private const RESOURCES = [
        'products' => 'max_products',
        'staff' => 'max_staff',
        'storage_mb' => 'max_storage_mb',
        'domains' => 'max_domains',
        'database_mb' => 'max_database_mb',
    ];

    private const COMMERCIAL = ['products', 'staff', 'storage_mb'];

    private const BYTES_PER_MB = 1048576;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * An absent limit on an existing active legacy plan means unlimited.
     * An absent or expired plan does not grant commercial resources.
     *
     * @return array<string, int|null>
     */
    public function limitsForTenant(Tenant $tenant): array
    {
        return $this->limitDetails($tenant)['limits'];
    }

    /**
     * @return array{active: bool, plan_limits: array<string, int|null>, overrides: array<string, int|null>, limits: array<string, int|null>}
     */
    private function limitDetails(Tenant $tenant, ?Plan $activePlan = null): array
    {
        $plan = $activePlan ?? app(TenantEntitlementService::class)->activePlan($tenant);
        $planData = is_array($plan?->limits) ? $plan->limits : [];
        $planLimits = [];

        foreach (self::RESOURCES as $resource => $limitKey) {
            if ($plan === null) {
                $planLimits[$resource] = in_array($resource, self::COMMERCIAL, true) ? 0 : null;

                continue;
            }

            // Explicit null under max_* must win over any legacy alias.
            $value = array_key_exists($limitKey, $planData)
                ? $planData[$limitKey]
                : ($planData[$resource] ?? null);
            $planLimits[$resource] = $this->storedLimit($resource, $value);
        }

        $override = TenantResourceOverride::query()->where('tenant_id', $tenant->id)->first();
        $overrides = $this->normalizedStoredOverrides($override?->limits);
        $limits = $plan === null ? $planLimits : array_replace($planLimits, $overrides);

        return [
            'active' => $plan !== null,
            'plan_limits' => $planLimits,
            'overrides' => $overrides,
            'limits' => $limits,
        ];
    }

    /** @return array<string, int|null> */
    private function normalizedStoredOverrides(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $normalized = [];

        foreach (self::RESOURCES as $resource => $alias) {
            if (array_key_exists($resource, $values)) {
                $normalized[$resource] = $this->storedLimit($resource, $values[$resource]);
            } elseif (array_key_exists($alias, $values)) {
                $normalized[$resource] = $this->storedLimit($resource, $values[$alias]);
            }
        }

        return $normalized;
    }

    private function storedLimit(string $resource, mixed $value): ?int
    {
        try {
            return $this->parseLimit($resource, $value);
        } catch (InvalidArgumentException) {
            // Invalid historical commercial limits must not grant access.
            return in_array($resource, self::COMMERCIAL, true) ? 0 : null;
        }
    }

    private function parseLimit(string $resource, mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $max = $resource === 'storage_mb' ? intdiv(PHP_INT_MAX, self::BYTES_PER_MB) : PHP_INT_MAX;

        if (is_int($value) && $value >= 0 && $value <= $max) {
            return $value;
        }

        // Laravel's integer validation also accepts integer strings.
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $digits = ltrim($value, '0');
            $number = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
            if ($number !== false) {
                return $number;
            }
        }

        throw new InvalidArgumentException('Invalid quota limit.');
    }

    /**
     * @return array<string, int|null>
     */
    public function usage(Tenant $tenant): array
    {
        return $this->collectUsage($tenant)['usage'];
    }

    /**
     * @return array{usage: array<string, int|null>, sources: array<string, string>, storage_bytes: int|null}
     */
    private function collectUsage(Tenant $tenant, bool $includeMonitoring = true): array
    {
        $products = null;
        $storageBytes = null;
        $staff = null;
        $domains = null;
        $databaseMb = null;
        $databaseSource = 'unavailable';

        if ($includeMonitoring) {
            [$products, $storageBytes, $databaseMb, $databaseSource] = $this->measureReportUsage($tenant);
            $staff = $this->measuredUsage($tenant, 'staff');
            $domains = $this->measuredUsage($tenant, 'domains');
        } else {
            $products = $this->measuredUsage($tenant, 'products');
            $storageBytes = $this->measuredUsage($tenant, 'storage_mb');
            $staff = $this->measuredUsage($tenant, 'staff');
        }

        $usage = [
            'products' => $products,
            'staff' => $staff,
            'storage_mb' => $storageBytes === null ? null : intdiv($storageBytes, self::BYTES_PER_MB) + ($storageBytes % self::BYTES_PER_MB === 0 ? 0 : 1),
            'domains' => $domains,
            'database_mb' => $databaseMb,
        ];
        $sources = [];
        foreach ($usage as $key => $value) {
            $sources[$key] = $value === null ? 'unavailable' : ($key === 'database_mb' ? $databaseSource : 'actual');
        }

        return ['usage' => $usage, 'sources' => $sources, 'storage_bytes' => $storageBytes];
    }

    /**
     * @return array{0: int|null, 1: int|null, 2: int|null, 3: string}
     */
    private function measureReportUsage(Tenant $tenant): array
    {
        try {
            return $this->inTenant($tenant, function (): array {
                $products = null;
                try {
                    if (Schema::hasTable('products')) {
                        $products = Product::query()->count();
                    }
                } catch (Throwable) {
                    $products = null;
                }

                $storageBytes = null;
                try {
                    if (Schema::hasTable('media') && Schema::hasColumn('media', 'size_bytes')) {
                        // A damaged negative or null measurement is not usable.
                        if (! Media::query()->whereNull('size_bytes')->orWhere('size_bytes', '<', 0)->exists()) {
                            $storageBytes = $this->parseLimit('products', Media::query()->sum('size_bytes'));
                        }
                    }
                } catch (Throwable) {
                    $storageBytes = null;
                }

                $databaseMb = null;
                $databaseSource = 'unavailable';
                try {
                    $connection = DB::connection();
                    if ($connection->getDriverName() === 'pgsql') {
                        $bytes = $this->measurePostgresSchemaBytes($connection->getName());
                        $databaseMb = (int) ceil($bytes / self::BYTES_PER_MB);
                        $databaseSource = 'actual';
                    } elseif (Schema::hasTable('site_pages')) {
                        $databaseMb = (int) ceil(((int) DB::table('site_pages')->count() * 4) / 1024);
                        $databaseSource = 'estimate';
                    }
                } catch (Throwable) {
                    $databaseMb = null;
                    $databaseSource = 'unavailable';
                }

                return [$products, $storageBytes, $databaseMb, $databaseSource];
            });
        } catch (Throwable) {
            // Monitoring data unavailable is not an observed zero.
            return [null, null, null, 'unavailable'];
        }
    }

    /**
     * Exact measured count (bytes for storage). Fail closed on missing data
     * rather than manufacturing zero usage. Keep low-overhead guards separate
     * from database-size monitoring.
     */
    private function measuredUsage(Tenant $tenant, string $resource): ?int
    {
        try {
            return match ($resource) {
                'staff' => UserTenant::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('role', '!=', 'owner')
                    ->count()
                    + StaffInvitation::query()
                        ->where('tenant_id', $tenant->id)
                        ->outstanding()
                        ->count(),
                'domains' => TenantDomain::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('kind', 'custom')
                    ->whereIn('status', ['pending', 'verified'])
                    ->count(),
                'products' => $this->inTenant($tenant, fn (): ?int => Schema::hasTable('products') ? Product::query()->count() : null),
                'storage_mb' => $this->inTenant($tenant, function (): ?int {
                    if (! Schema::hasTable('media') || ! Schema::hasColumn('media', 'size_bytes')) {
                        return null;
                    }

                    // A damaged negative or null measurement is not usable.
                    if (Media::query()->whereNull('size_bytes')->orWhere('size_bytes', '<', 0)->exists()) {
                        return null;
                    }

                    return $this->parseLimit('products', Media::query()->sum('size_bytes'));
                }),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function inTenant(Tenant $tenant, callable $callback): mixed
    {
        // Do not tear down the current tenant connection inside a guarded write.
        if (tenancy()->initialized && (string) tenant('id') === (string) $tenant->id) {
            return $callback();
        }

        return $tenant->run($callback);
    }

    public function measurePostgresSchemaBytes(string $connectionName, ?string $schema = null): int
    {
        $connection = DB::connection($connectionName);

        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('measurePostgresSchemaBytes chỉ dùng cho PostgreSQL.');
        }

        if ($schema === null) {
            $row = $connection->selectOne('SELECT current_schema() AS schema');
            $schema = (string) ($row->schema ?? '');
        }

        if ($schema === '') {
            throw new RuntimeException('Không xác định được schema hiện tại.');
        }

        $row = $connection->selectOne(
            'SELECT COALESCE(SUM(pg_total_relation_size(format(\'%I.%I\', schemaname, relname)::regclass)), 0) AS bytes FROM pg_stat_user_tables WHERE schemaname = ?',
            [$schema],
        );

        return (int) ($row->bytes ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function report(Tenant $tenant, bool $includeMonitoring = true): array
    {
        $details = $this->collectUsage($tenant, $includeMonitoring);
        $usage = $details['usage'];
        $entitlement = $this->limitDetails($tenant);
        $limits = $entitlement['limits'];
        $exceeded = [];
        $remaining = [];

        foreach ($limits as $resource => $limit) {
            $count = $usage[$resource] ?? null;
            if ($limit !== null && $count !== null && $count > $limit) {
                $exceeded[] = $resource;
            }
            $remaining[$resource] = $limit === null || $count === null ? null : max(0, $limit - $count);
        }

        $storageBytes = $details['storage_bytes'];
        $storageLimitBytes = $limits['storage_mb'] === null ? null : $limits['storage_mb'] * self::BYTES_PER_MB;

        return $entitlement + [
            'usage' => $usage,
            'exceeded' => $exceeded,
            'sources' => $details['sources'],
            'database_mb_is_estimate' => $details['sources']['database_mb'] === 'estimate',
            'remaining' => $remaining,
            'storage_bytes' => $storageBytes,
            'storage_limit_bytes' => $storageLimitBytes,
            'storage_remaining_bytes' => $storageBytes === null || $storageLimitBytes === null
                ? null : max(0, $storageLimitBytes - $storageBytes),
        ];
    }

    public function assertWithin(Tenant $tenant, string $resource, int $increment = 1): void
    {
        if (! in_array($resource, self::COMMERCIAL, true)) {
            // Database and custom-domain usage are monitoring, not enforced entitlements.
            return;
        }
        if ($resource === 'storage_mb') {
            if ($increment < 0 || $increment > intdiv(PHP_INT_MAX, self::BYTES_PER_MB)) {
                throw new InvalidArgumentException('Invalid quota increment.');
            }

            $this->assertStorageBytes($tenant, $increment * self::BYTES_PER_MB);

            return;
        }

        $this->assertGrowth($tenant, $resource, $increment);
    }

    public function assertStorageBytes(Tenant $tenant, int $incrementBytes): void
    {
        $this->assertGrowth($tenant, 'storage_mb', $incrementBytes);
    }

    private function assertGrowth(Tenant $tenant, string $resource, int $increment): void
    {
        if ($increment < 0) {
            throw new InvalidArgumentException('Invalid quota increment.');
        }

        $plan = app(TenantEntitlementService::class)->requireActive($tenant);

        // A reserved seat being accepted or renewed is not a new seat, even
        // after a downgrade. The subscription still has to be active.
        if ($increment === 0) {
            return;
        }

        $limit = $this->limitDetails($tenant, $plan)['limits'][$resource];
        $usage = $this->measuredUsage($tenant, $resource);

        if ($usage === null) {
            throw ValidationException::withMessages([
                $resource => ['Chưa xác minh được mức sử dụng tài nguyên. Vui lòng thử lại.'],
            ]);
        }

        if ($limit === null) {
            return;
        }

        $maximum = $resource === 'storage_mb' ? $limit * self::BYTES_PER_MB : $limit;

        // Compare against the remaining capacity to avoid integer overflow.
        if ($usage > $maximum || $increment > $maximum - $usage) {
            throw ValidationException::withMessages([
                $resource => ["Đã vượt giới hạn gói hiện tại ({$limit})."],
            ]);
        }
    }

    /**
     * Serialize commercial quota checks and writes on the central tenant row
     * so concurrent requests cannot both consume the last slot/byte.
     */
    public function withTenantLock(Tenant $tenant, callable $callback): mixed
    {
        $central = $this->centralConnection();

        return DB::connection($central)->transaction(function () use ($central, $tenant, $callback) {
            $locked = Tenant::on($central)->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            return $callback($locked);
        });
    }

    public function enforce(Tenant $tenant, string $resource, int $increment, callable $callback): mixed
    {
        return $this->withTenantLock($tenant, function (Tenant $locked) use ($resource, $increment, $callback) {
            $this->assertWithin($locked, $resource, $increment);

            return $callback();
        });
    }

    public function enforceStorageBytes(Tenant $tenant, int $incrementBytes, callable $callback): mixed
    {
        return $this->withTenantLock($tenant, function (Tenant $locked) use ($incrementBytes, $callback) {
            $this->assertStorageBytes($locked, $incrementBytes);

            return $callback();
        });
    }

    /**
     * @param  array<string, mixed>  $limits
     * @param  array<int, string>  $reset
     */
    public function setOverride(Tenant $tenant, array $limits, User $actor, ?string $reason = null, array $reset = []): array
    {
        $normalized = [];

        foreach ($limits as $key => $value) {
            $resource = $this->normalizeResourceKey((string) $key);

            if ($resource === null) {
                throw ValidationException::withMessages(["limits.{$key}" => ["Giới hạn [{$key}] không được hỗ trợ."]]);
            }

            try {
                $parsed = $this->parseLimit($resource, $value);
                // New edits share the plan editor's integer limit bound;
                // existing stored limits are read with their safe legacy range.
                if ($parsed !== null && $parsed > 2147483647) {
                    throw new InvalidArgumentException('Quota limit too large.');
                }
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(["limits.{$key}" => ['Giá trị giới hạn phải là số nguyên từ 0 đến 2147483647 hoặc null.']]);
            }

            if (array_key_exists($resource, $normalized) && $normalized[$resource] !== $parsed) {
                throw ValidationException::withMessages(["limits.{$key}" => ['Giá trị giới hạn bị trùng và không khớp.']]);
            }

            $normalized[$resource] = $parsed;
        }

        $resetKeys = [];
        foreach ($reset as $key) {
            $resource = $this->normalizeResourceKey((string) $key);
            if ($resource === null || array_key_exists($resource, $normalized)) {
                throw ValidationException::withMessages(['reset' => ['Không thể vừa đặt vừa kế thừa cùng một giới hạn hoặc dùng giới hạn không hợp lệ.']]);
            }
            $resetKeys[] = $resource;
        }

        return $this->withTenantLock($tenant, function (Tenant $locked) use ($normalized, $resetKeys, $actor, $reason): array {
            $before = $this->limitsForTenant($locked);
            $override = TenantResourceOverride::query()->firstOrNew(['tenant_id' => $locked->id]);
            $existing = $this->normalizedStoredOverrides($override->limits);
            $newLimits = array_replace($existing, $normalized);
            foreach ($resetKeys as $resource) {
                unset($newLimits[$resource]);
            }

            $override->limits = $newLimits;
            $override->updated_by = $actor->id;
            $override->reason = $reason;
            $override->save();

            $after = $this->limitsForTenant($locked);
            $this->audit->record($actor, 'tenant.limits_updated', 'tenant', $locked->id, 'success', $reason, [
                'before' => $before, 'after' => $after, 'overrides_before' => $existing, 'overrides_after' => $newLimits,
            ]);

            return $this->report($locked);
        });
    }

    private function normalizeResourceKey(string $key): ?string
    {
        if (array_key_exists($key, self::RESOURCES)) {
            return $key;
        }

        $flipped = array_flip(self::RESOURCES);

        return $flipped[$key] ?? null;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
