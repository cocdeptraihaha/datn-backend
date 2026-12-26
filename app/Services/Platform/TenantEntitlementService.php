<?php

namespace App\Services\Platform;

use App\Models\FeatureFlag;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantFeatureFlagOverride;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

final class TenantEntitlementService
{
    public const AI_FEATURES = ['ai_admin', 'ai_puck', 'ai_storefront'];

    public function activePlan(Tenant $tenant): ?Plan
    {
        return TenantPlanResolver::current($tenant);
    }

    public function hasActive(Tenant $tenant): bool
    {
        return $this->activePlan($tenant) !== null;
    }

    public function requireActive(Tenant $tenant): Plan
    {
        $plan = $this->activePlan($tenant);

        if ($plan === null) {
            throw ValidationException::withMessages([
                'subscription' => ['Cửa hàng chưa có gói cước hiệu lực. Vui lòng gia hạn hoặc đăng ký gói để thêm tài nguyên.'],
            ]);
        }

        return $plan;
    }

    /**
     * An absent AI key on a valid pre-existing plan keeps compatibility.
     * Explicit false denies the feature; tenant preferences and RBAC can
     * restrict access further but cannot grant a feature denied by the plan.
     *
     * @return array<string, bool>
     */
    public function features(?Tenant $tenant): array
    {
        $features = array_fill_keys(self::AI_FEATURES, false);
        if ($tenant === null || $tenant->status !== 'active') {
            return $features;
        }

        $plan = $this->activePlan($tenant);
        if ($plan === null) {
            return $features;
        }

        $configuration = is_array($plan->features) ? $plan->features : [];
        $flags = FeatureFlag::query()->whereIn('key', self::AI_FEATURES)->get()->keyBy('key');
        $overrides = TenantFeatureFlagOverride::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('feature_flag_id', $flags->pluck('id'))
            ->get()
            ->keyBy('feature_flag_id');

        foreach (self::AI_FEATURES as $key) {
            $allowed = ! array_key_exists($key, $configuration) || $configuration[$key] === true;
            $flag = $flags->get($key);
            $override = $flag ? $overrides->get($flag->id) : null;
            // Platform kill-switch and an explicit per-tenant operational
            // disable are separate from (and can only narrow) plan rights.
            $features[$key] = $allowed
                && ($flag === null || $flag->is_active)
                && ($override === null || $override->enabled);
        }

        return $features;
    }

    public function currentTenant(): ?Tenant
    {
        $id = tenant('id');

        return $id ? Tenant::query()->find($id) : null;
    }

    /** @return array<string, bool> */
    public function currentFeatures(): array
    {
        return $this->features($this->currentTenant());
    }

    public function requireFeature(string $key): void
    {
        if (! ($this->currentFeatures()[$key] ?? false)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Gói cước hiện tại không cho phép sử dụng chức năng AI này.',
                'code' => 'plan_feature_unavailable',
                'feature' => $key,
            ], 403));
        }
    }
}
