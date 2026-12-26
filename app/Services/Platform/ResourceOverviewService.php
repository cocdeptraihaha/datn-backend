<?php

namespace App\Services\Platform;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class ResourceOverviewService
{
    private const CACHE_PREFIX = 'platform:resource-report:';

    private const CACHE_TTL_SECONDS = 300;

    private const COMMERCIAL_LIMITS = [
        ['key' => 'products', 'canonical' => 'max_products'],
        ['key' => 'staff', 'canonical' => 'max_staff'],
        ['key' => 'storage_mb', 'canonical' => 'max_storage_mb'],
    ];

    public function __construct(
        private readonly QuotaService $quotas,
        private readonly DomainService $domains,
        private readonly PlatformPermissionService $permissions,
    ) {}

    public function legacy(): array
    {
        $tenants = Tenant::assigned()
            ->orderBy('id')
            ->get()
            ->map(fn (Tenant $tenant) => $this->row($tenant, $this->quotas->report($tenant)))
            ->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'tenants' => $tenants,
        ];
    }

    public function paginated(
        User $actor,
        ?string $search,
        ?string $status,
        int $page,
        int $perPage,
        bool $refresh,
    ): array {
        $canViewDomains = $this->permissions->allows($actor, 'tenants.view');

        $query = Tenant::assigned()->select(['id', 'status', 'data']);

        if ($search !== null && $search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($nested) use ($like, $canViewDomains) {
                $nested->whereLike('id', $like)
                    ->orWhereLike('data->store_name', $like);

                if ($canViewDomains) {
                    $nested->orWhereHas('domainRequests', fn ($domainQuery) => $domainQuery->whereLike('domain', $like));
                }
            });
        }

        $query->orderBy('id');

        if ($status !== null && $status !== '') {
            $entries = [];
            foreach ($query->get() as $tenant) {
                $entry = $this->cachedReport($tenant, $refresh);
                if ($this->statusOf($entry['report']) === $status) {
                    $entries[] = [$tenant, $entry];
                }
            }

            $total = count($entries);
            $lastPage = max(1, (int) ceil($total / $perPage));
            $slice = array_slice($entries, ($page - 1) * $perPage, $perPage);
        } else {
            $paginator = $query->paginate($perPage, ['*'], 'page', $page);

            $slice = [];
            foreach ($paginator->items() as $tenant) {
                $slice[] = [$tenant, $this->cachedReport($tenant, $refresh)];
            }

            $total = $paginator->total();
            $lastPage = $paginator->lastPage();
        }

        $rows = [];
        $timestamps = [];
        foreach ($slice as [$tenant, $entry]) {
            $rows[] = $this->row($tenant, $entry['report']);
            if (is_string($entry['generated_at'] ?? null)) {
                $timestamps[] = $entry['generated_at'];
            }
        }

        $payload = [
            'generated_at' => $timestamps === [] ? now()->toIso8601String() : min($timestamps),
            'tenants' => $rows,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];

        if ($canViewDomains) {
            $payload['domains'] = $this->domainsFor($slice);
        }

        return $payload;
    }

    public function forget(Tenant|string $tenant): void
    {
        $id = $tenant instanceof Tenant ? $tenant->getKey() : $tenant;

        Cache::forget(self::CACHE_PREFIX.$id);
    }

    /**
     * @return array{report: array<string, mixed>, generated_at: string}
     */
    private function cachedReport(Tenant $tenant, bool $refresh): array
    {
        $key = self::CACHE_PREFIX.$tenant->getKey();

        if (! $refresh) {
            $cached = Cache::get($key);
            if (is_array($cached) && is_array($cached['report'] ?? null) && is_string($cached['generated_at'] ?? null)) {
                return $cached;
            }
        }

        $entry = [
            'report' => $this->quotas->report($tenant),
            'generated_at' => now()->toIso8601String(),
        ];

        Cache::put($key, $entry, now()->addSeconds(self::CACHE_TTL_SECONDS));

        return $entry;
    }

    /**
     * @param  array<int, array{0: Tenant, 1: array{report: array<string, mixed>, generated_at: string}}>  $slice
     * @return array<int, array<string, mixed>>
     */
    private function domainsFor(array $slice): array
    {
        if ($slice === []) {
            return [];
        }

        $tenantIds = [];
        $tenants = [];
        foreach ($slice as [$tenant]) {
            $tenantIds[] = (string) $tenant->id;
            $tenants[(string) $tenant->id] = [
                'id' => $tenant->id,
                'name' => $tenant->store_name ?? $tenant->id,
                'status' => $tenant->status,
            ];
        }

        return TenantDomain::query()
            ->whereIn('tenant_id', $tenantIds)
            ->orderBy('id')
            ->get()
            ->map(fn (TenantDomain $domain) => $this->domains->row($domain) + [
                'tenant' => $tenants[(string) $domain->tenant_id] ?? null,
            ])
            ->all();
    }

    private function row(Tenant $tenant, array $report): array
    {
        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->store_name ?? $tenant->id,
                'status' => $tenant->status,
            ],
            'report' => $report,
        ];
    }

    /**
     * Mirrors the frontend resourceRowStatus helper.
     *
     * @param  array<string, mixed>  $report
     */
    private function statusOf(array $report): string
    {
        $active = $report['active'] ?? null;
        $active = is_bool($active) ? $active : ($report['valid'] ?? null);

        if ($active === false) {
            return 'invalid';
        }

        if ($active !== true) {
            return 'unknown';
        }

        $exceeded = is_array($report['exceeded'] ?? null) ? $report['exceeded'] : [];
        foreach ($exceeded as $key) {
            if (! is_string($key)) {
                continue;
            }
            foreach (self::COMMERCIAL_LIMITS as $field) {
                if ($key === $field['key'] || $key === $field['canonical']) {
                    return 'over';
                }
            }
        }

        $near = false;
        $unknown = false;

        foreach (self::COMMERCIAL_LIMITS as $field) {
            [$usedDefined, $used] = $this->readResourceValue($report['usage'] ?? null, $field['key']);
            $used = $usedDefined && $used !== null ? $used : null;

            [$limitDefined, $limit] = $this->readResourceValue($report['limits'] ?? null, $field['key']);

            if ($used === null || ! $limitDefined) {
                $unknown = true;

                continue;
            }

            if ($limit === null) {
                continue;
            }

            if ($used > $limit) {
                return 'over';
            }

            if ($limit == 0 || $used / $limit >= 0.8) {
                $near = true;
            }
        }

        if ($near) {
            return 'near';
        }

        if ($unknown) {
            return 'unknown';
        }

        return 'ok';
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array{0: bool, 1: int|float|null}
     */
    private function readResourceValue(?array $values, string $key): array
    {
        if (! is_array($values)) {
            return [false, null];
        }

        $canonical = 'max_'.$key;
        if (array_key_exists($key, $values)) {
            $value = $values[$key];
        } elseif (array_key_exists($canonical, $values)) {
            $value = $values[$canonical];
        } else {
            return [false, null];
        }

        if ($value === null) {
            return [true, null];
        }

        if (is_int($value) && $value >= 0) {
            return [true, $value];
        }

        if (is_float($value) && is_finite($value) && $value >= 0) {
            return [true, $value];
        }

        return [false, null];
    }
}
