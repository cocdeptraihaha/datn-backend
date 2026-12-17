<?php

namespace App\Services\Platform;

use App\Models\FeatureFlag;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantFeatureFlagOverride;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeatureFlagService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Priority: tenant override > tenant features_override > plan feature > global default.
     */
    public function enabled(string $key, ?Tenant $tenant = null): bool
    {
        $flag = FeatureFlag::query()->where('key', $key)->first();

        if ($flag !== null && ! $flag->is_active) {
            return false;
        }

        if ($tenant !== null) {
            $override = $flag !== null
                ? TenantFeatureFlagOverride::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('feature_flag_id', $flag->id)
                    ->first()
                : null;

            if ($override !== null) {
                return (bool) $override->enabled;
            }

            $tenantOverride = $tenant->features_override;

            if (is_array($tenantOverride)) {
                if (array_key_exists($key, $tenantOverride)) {
                    return (bool) $tenantOverride[$key];
                }

                if (in_array($key, $tenantOverride, true)) {
                    return true;
                }
            }

            $plan = $this->planForTenant($tenant);

            if ($plan !== null && $this->planGrantsFeature($plan, $key)) {
                return true;
            }
        }

        return $flag !== null && (bool) $flag->default_enabled;
    }

    public function planGrantsFeature(Plan $plan, string $key): bool
    {
        $features = $plan->features;

        if (is_array($features)) {
            if (array_key_exists($key, $features) && is_bool($features[$key])) {
                return $features[$key];
            }

            if (in_array($key, $features, true)
                || in_array('feature:'.$key, $features, true)
                || in_array('component:'.$key, $features, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, bool>
     */
    public function allForTenant(?Tenant $tenant): array
    {
        $out = [];

        foreach (FeatureFlag::query()->orderBy('key')->get() as $flag) {
            $out[$flag->key] = $this->enabled($flag->key, $tenant);
        }

        if ($tenant !== null) {
            $plan = $this->planForTenant($tenant);

            if ($plan !== null && is_array($plan->features)) {
                foreach ($plan->features as $featureKey => $featureValue) {
                    if (is_string($featureKey) && is_bool($featureValue)) {
                        $out[$featureKey] ??= $featureValue;
                    } elseif (is_string($featureValue)) {
                        $normalized = str_starts_with($featureValue, 'feature:')
                            ? substr($featureValue, 8)
                            : (str_starts_with($featureValue, 'component:') ? substr($featureValue, 10) : $featureValue);
                        $out[$normalized] ??= true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tenantOverrides(Tenant $tenant): array
    {
        $flags = FeatureFlag::query()->orderBy('key')->get();
        $overrides = TenantFeatureFlagOverride::query()
            ->where('tenant_id', $tenant->id)
            ->get()
            ->keyBy('feature_flag_id');

        return $flags->map(function (FeatureFlag $flag) use ($tenant, $overrides) {
            $override = $overrides->get($flag->id);

            return [
                'key' => $flag->key,
                'name' => $flag->name,
                'default_enabled' => (bool) $flag->default_enabled,
                'is_active' => (bool) $flag->is_active,
                'override' => $override ? (bool) $override->enabled : null,
                'effective' => $this->enabled($flag->key, $tenant),
            ];
        })->all();
    }

    /**
     * @param  array<string, bool>  $overrides
     */
    public function setTenantOverrides(Tenant $tenant, array $overrides, User $actor, ?string $reason = null): array
    {
        DB::connection($this->centralConnection())->transaction(function () use ($tenant, $overrides, $actor, $reason) {
            foreach ($overrides as $key => $enabled) {
                $flag = FeatureFlag::query()->where('key', $key)->first();

                if ($flag === null) {
                    throw ValidationException::withMessages(["overrides.{$key}" => ["Feature flag [{$key}] không tồn tại."]]);
                }

                $row = TenantFeatureFlagOverride::query()->firstOrNew([
                    'tenant_id' => $tenant->id,
                    'feature_flag_id' => $flag->id,
                ]);

                $row->enabled = (bool) $enabled;
                $row->updated_by = $actor->id;
                $row->save();
            }

            $this->audit->record($actor, 'tenant.feature_flags_updated', 'tenant', $tenant->id, 'success', $reason, ['overrides' => $overrides]);
        });

        return $this->tenantOverrides($tenant);
    }

    public function createFlag(array $data, User $actor): FeatureFlag
    {
        $flag = FeatureFlag::create([
            'key' => $data['key'],
            'name' => $data['name'] ?? $data['key'],
            'description' => $data['description'] ?? null,
            'default_enabled' => (bool) ($data['default_enabled'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        $this->audit->record($actor, 'feature_flag.created', 'feature_flag', $flag->id, 'success', null, ['flag' => $flag->toArray()]);

        return $flag;
    }

    public function updateFlag(FeatureFlag $flag, array $data, User $actor): FeatureFlag
    {
        $before = $flag->only(['name', 'description', 'default_enabled', 'is_active']);
        $flag->fill($data)->save();

        $this->audit->record($actor, 'feature_flag.updated', 'feature_flag', $flag->id, 'success', null, ['before' => $before, 'after' => $flag->only(['name', 'description', 'default_enabled', 'is_active'])]);

        return $flag;
    }

    public function deleteFlag(FeatureFlag $flag, User $actor): void
    {
        $flag->delete();
        $this->audit->record($actor, 'feature_flag.deleted', 'feature_flag', $flag->id, 'success', null, ['key' => $flag->key]);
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
