<?php

namespace App\Services\Platform;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;

final class TenantPlanResolver
{
    public static function current(Tenant $tenant): ?Plan
    {
        $subscription = Subscription::query()
            ->with('plan')
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'trialing'])
            ->orderByDesc('id')
            ->first();

        return $subscription?->plan;
    }
}
