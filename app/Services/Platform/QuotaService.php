<?php

namespace App\Services\Platform;

use App\Models\Media;
use App\Models\Plan;
use App\Models\Product;
use App\Models\StaffInvitation;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantResourceOverride;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class QuotaService
{
    private const RESOURCES = [
        'products' => 'max_products',
        'staff' => 'max_staff',
        'storage_mb' => 'max_storage_mb',
        'domains' => 'max_domains',
        'database_mb' => 'max_database_mb',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function limitsForTenant(Tenant $tenant): array
    {
        $plan = $this->planForTenant($tenant);
        $planLimits = is_array($plan?->limits) ? $plan->limits : [];
        $limits = [];

        foreach (self::RESOURCES as $resource => $limitKey) {
            $value = $planLimits[$limitKey] ?? $planLimits[$resource] ?? null;
            $limits[$resource] = ($value === null || $value === '') ? null : (int) $value;
        }

        $override = TenantResourceOverride::query()->where('tenant_id', $tenant->id)->first();

        if ($override !== null && is_array($override->limits)) {
            foreach ($override->limits as $key => $value) {
                $resource = $this->normalizeResourceKey((string) $key);

                if ($resource !== null) {
                    $limits[$resource] = ($value === null || $value === '') ? null : (int) $value;
                }
            }
        }

        return $limits;
    }

    /**
     * @return array<string, int>
     */
    public function usage(Tenant $tenant): array
    {
        return $this->collectUsage($tenant)['usage'];
    }

    /**
     * @return array{usage: array<string, int>, database_mb_source: string}
     */
    private function collectUsage(Tenant $tenant): array
    {
        $products = 0;
        $storageBytes = 0;
        $databaseMb = 0;
        $databaseSource = 'unavailable';

        try {
            $tenant->run(function () use (&$products, &$storageBytes, &$databaseMb, &$databaseSource) {
                $connection = DB::connection();
                $driver = $connection->getDriverName();

                if (Schema::hasTable('products')) {
                    $products = Product::query()->count();
                }

                if (Schema::hasTable('media')) {
                    $storageBytes = (int) Media::query()->sum('size_bytes');
                }

                if ($driver === 'pgsql') {
                    try {
                        $bytes = $this->measurePostgresSchemaBytes($connection->getName());
                        $databaseMb = (int) ceil($bytes / 1048576);
                        $databaseSource = 'actual';
                    } catch (\Throwable) {
                        $databaseMb = 0;
                        $databaseSource = 'unavailable';
                    }
                } else {
                    // SQLite (flat test DB) không có schema/relation size thật: đánh dấu ước lượng.
                    if (Schema::hasTable('site_pages')) {
                        $databaseMb = (int) ceil(((int) DB::table('site_pages')->count() * 4) / 1024);
                    }
                    $databaseSource = 'estimate';
                }
            });
        } catch (\Throwable) {
            // Tenant schema not ready: usage stays at the known-safe baseline.
        }

        $staff = UserTenant::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', '!=', 'owner')
            ->count()
            + StaffInvitation::query()
                ->where('tenant_id', $tenant->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->count();

        $domains = TenantDomain::query()
            ->where('tenant_id', $tenant->id)
            ->where('kind', 'custom')
            ->whereIn('status', ['pending', 'verified'])
            ->count();

        return [
            'usage' => [
                'products' => $products,
                'staff' => $staff,
                'storage_mb' => (int) ceil($storageBytes / 1048576),
                'domains' => $domains,
                'database_mb' => $databaseMb,
            ],
            'database_mb_source' => $databaseSource,
        ];
    }

    /**
     * Sum table/index/toast bytes for one schema on PostgreSQL using a bound
     * schema parameter and format('%I.%I') quoting (no raw identifier injection).
     */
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
     * @return array{usage: array<string, int>, limits: array<string, int|null>, exceeded: array<int, string>, sources: array<string, string>, database_mb_is_estimate: bool}
     */
    public function report(Tenant $tenant): array
    {
        $details = $this->collectUsage($tenant);
        $usage = $details['usage'];
        $limits = $this->limitsForTenant($tenant);
        $exceeded = [];

        foreach ($limits as $resource => $limit) {
            if ($limit !== null && ($usage[$resource] ?? 0) > $limit) {
                $exceeded[] = $resource;
            }
        }

        return [
            'usage' => $usage,
            'limits' => $limits,
            'exceeded' => $exceeded,
            'sources' => ['database_mb' => $details['database_mb_source']],
            'database_mb_is_estimate' => $details['database_mb_source'] === 'estimate',
        ];
    }

    public function assertWithin(Tenant $tenant, string $resource, int $increment = 1): void
    {
        if (! isset(self::RESOURCES[$resource])) {
            return;
        }

        $limits = $this->limitsForTenant($tenant);
        $limit = $limits[$resource] ?? null;

        if ($limit === null) {
            return;
        }

        $usage = $this->usage($tenant)[$resource] ?? 0;

        if ($usage + $increment > $limit) {
            throw ValidationException::withMessages([
                $resource => ["Đã vượt giới hạn gói hiện tại ({$limit})."],
            ]);
        }
    }

    /**
     * Serialize quota checks on the central tenant row so two concurrent requests
     * at the last slot cannot both pass.
     */
    public function enforce(Tenant $tenant, string $resource, int $increment, callable $callback): mixed
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($tenant, $resource, $increment, $callback) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $this->assertWithin($tenant, $resource, $increment);

            return $callback();
        });
    }

    /**
     * @param  array<string, mixed>  $limits
     */
    public function setOverride(Tenant $tenant, array $limits, User $actor, ?string $reason = null): array
    {
        $normalized = [];

        foreach ($limits as $key => $value) {
            $resource = $this->normalizeResourceKey((string) $key);

            if ($resource === null) {
                throw ValidationException::withMessages(["limits.{$key}" => ["Giới hạn [{$key}] không được hỗ trợ."]]);
            }

            if ($value !== null && (! is_numeric($value) || (int) $value < 0)) {
                throw ValidationException::withMessages(["limits.{$key}" => ['Giá trị giới hạn phải là số nguyên không âm hoặc null.']]);
            }

            $normalized[$resource] = $value === null ? null : (int) $value;
        }

        $before = $this->limitsForTenant($tenant);

        $override = TenantResourceOverride::query()->firstOrNew(['tenant_id' => $tenant->id]);
        // Giữ các override cũ không được gửi lên trong lần cập nhật này.
        $existing = is_array($override->limits) ? $override->limits : [];
        foreach ($existing as $key => $value) {
            $resource = $this->normalizeResourceKey((string) $key);
            if ($resource !== null && ! array_key_exists($resource, $normalized)) {
                $normalized[$resource] = $value === null ? null : (int) $value;
            }
        }
        $override->limits = $normalized;
        $override->updated_by = $actor->id;
        $override->reason = $reason;
        $override->save();

        $after = $this->limitsForTenant($tenant);

        $this->audit->record($actor, 'tenant.limits_updated', 'tenant', $tenant->id, 'success', $reason, ['before' => $before, 'after' => $after]);

        return $this->report($tenant);
    }

    private function normalizeResourceKey(string $key): ?string
    {
        if (array_key_exists($key, self::RESOURCES)) {
            return $key;
        }

        $flipped = array_flip(self::RESOURCES);

        return $flipped[$key] ?? null;
    }

    private function planForTenant(Tenant $tenant): ?Plan
    {
        $subscription = Subscription::query()
            ->with('plan')
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'trialing'])
            ->orderByDesc('id')
            ->first();

        return $subscription?->plan;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
