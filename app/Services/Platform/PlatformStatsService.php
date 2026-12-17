<?php

namespace App\Services\Platform;

use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

class PlatformStatsService
{
    /**
     * @return array<string, int>
     */
    public function tenantAndSubscriptionCounts(): array
    {
        $query = Tenant::query()->assigned();

        $total = (clone $query)->count();
        $active = (clone $query)->where('status', 'active')->count();
        $suspended = (clone $query)->where('status', 'suspended')->count();

        $trialing = 0;
        $expired = 0;
        $paidActive = 0;

        $tenants = (clone $query)->with('subscriptions.plan')->get();

        foreach ($tenants as $tenant) {
            $state = $this->subscriptionState($tenant);

            if ($state === 'trialing') {
                $trialing++;
            } elseif ($state === 'expired') {
                $expired++;
            } elseif ($state === 'active_paid') {
                $paidActive++;
            }
        }

        return [
            'total_tenants' => $total,
            'active_tenants' => $active,
            'suspended_tenants' => $suspended,
            'trialing_tenants' => $trialing,
            'expired_tenants' => $expired,
            'paid_active_tenants' => $paidActive,
        ];
    }

    public function activeTenantsCount(): int
    {
        return Tenant::query()->assigned()->where('status', 'active')->count();
    }

    public function mrr(): float
    {
        $tenants = Tenant::query()->assigned()->with('subscriptions.plan')->get();
        $mrr = 0.0;

        foreach ($tenants as $tenant) {
            $subscription = $this->effectivePaidSubscription($tenant);

            if ($subscription === null || $subscription->plan === null) {
                continue;
            }

            $price = (float) $subscription->plan->price;
            $mrr += $subscription->plan->interval === 'year' ? $price / 12 : $price;
        }

        return round($mrr, 2);
    }

    public function subscriptionState(Tenant $tenant): string
    {
        $subscriptions = $tenant->subscriptions->sortByDesc('id');
        $latest = $subscriptions->first();

        if ($latest === null) {
            return 'none';
        }

        $now = now();

        if ($latest->status === 'trialing' && $latest->trial_ends_at !== null && $latest->trial_ends_at->isFuture()) {
            return 'trialing';
        }

        if ($latest->status === 'active' && ($latest->ends_at === null || $latest->ends_at->isFuture())) {
            return ((float) ($latest->plan?->price ?? 0)) > 0 ? 'active_paid' : 'active_free';
        }

        if ($latest->status === 'expired' || $latest->status === 'cancelled') {
            return $latest->status === 'cancelled' ? 'cancelled' : 'expired';
        }

        if (in_array($latest->status, ['trialing', 'active'], true) && ($latest->trial_ends_at ?? $latest->ends_at) !== null) {
            $expiry = $latest->status === 'trialing' ? $latest->trial_ends_at : $latest->ends_at;

            if ($expiry !== null && $expiry->lessThanOrEqualTo($now)) {
                return 'expired';
            }
        }

        return $latest->status;
    }

    public function effectivePaidSubscription(Tenant $tenant): ?Subscription
    {
        $candidates = $tenant->subscriptions
            ->filter(fn (Subscription $subscription) => $subscription->status === 'active'
                && ($subscription->ends_at === null || $subscription->ends_at->isFuture())
                && ((float) ($subscription->plan?->price ?? 0)) > 0)
            ->sortByDesc('id');

        return $candidates->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function planBreakdown(): array
    {
        $tenants = Tenant::query()->assigned()->with('subscriptions.plan')->get();
        $counts = [];

        foreach ($tenants as $tenant) {
            $effective = $this->effectiveSubscription($tenant);

            if ($effective === null) {
                continue;
            }

            $planId = $effective->plan_id;
            $counts[$planId] = ($counts[$planId] ?? 0) + 1;
        }

        return Plan::query()
            ->orderBy('price')
            ->get(['id', 'name', 'slug', 'price', 'interval', 'limits', 'features', 'is_active', 'trial_days', 'created_at', 'updated_at'])
            ->map(function (Plan $plan) use ($counts) {
                $row = (new PlanResource($plan))->resolve();

                return $row + ['effective_subscriptions_count' => (int) ($counts[$plan->id] ?? 0)];
            })
            ->all();
    }

    public function effectiveSubscription(Tenant $tenant): ?Subscription
    {
        $candidates = $tenant->subscriptions
            ->filter(function (Subscription $subscription) {
                if (! in_array($subscription->status, ['active', 'trialing'], true)) {
                    return false;
                }

                $expiry = $subscription->status === 'trialing'
                    ? $subscription->trial_ends_at
                    : $subscription->ends_at;

                return $expiry === null || $expiry->isFuture();
            })
            ->sortByDesc('id');

        return $candidates->first();
    }

    public function assignedAt(Tenant $tenant): Carbon
    {
        $earliestDomain = $tenant->domains?->min('created_at');
        $createdAt = $tenant->created_at;

        if ($earliestDomain !== null && ($createdAt === null || $earliestDomain->lt($createdAt))) {
            return $earliestDomain instanceof Carbon ? $earliestDomain : Carbon::parse($earliestDomain);
        }

        return $createdAt instanceof Carbon ? $createdAt : Carbon::parse($createdAt ?? now());
    }
}
