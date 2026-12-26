<?php

namespace App\Services\Platform;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Carbon\Carbon;

final class TenantPlanResolver
{
    public static function latest(Tenant $tenant, bool $lock = false): ?Subscription
    {
        if (! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
            return null;
        }

        return Subscription::query()
            ->with('plan')
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * The latest assigned subscription owns the entitlement; an older row
     * cannot resurrect access after a cancellation, downgrade or expiry.
     * This is read-only and works even before the expiry scheduler executes.
     */
    public static function effectiveSubscription(Tenant $tenant): ?Subscription
    {
        $latest = self::latest($tenant);

        return $latest !== null && self::isEffective($latest) ? $latest : null;
    }

    /** A partially selected/unsaved model may omit the persisted start date. */
    public static function periodStart(Subscription $subscription): ?Carbon
    {
        return isset($subscription->getAttributes()['starts_at']) ? $subscription->starts_at : null;
    }

    public static function periodEnd(Subscription $subscription): ?Carbon
    {
        return $subscription->status === 'trialing'
            ? ($subscription->trial_ends_at ?? $subscription->ends_at)
            : $subscription->ends_at;
    }

    public static function status(?Subscription $subscription, ?Carbon $now = null): string
    {
        if ($subscription === null) {
            return 'none';
        }

        $now ??= now();
        $status = $subscription->status;

        if (in_array($status, ['active', 'trialing'], true)) {
            $end = self::periodEnd($subscription);
            if (($end !== null && $end->lessThanOrEqualTo($now)) || ($status === 'trialing' && $end === null)) {
                return 'expired';
            }

            if (self::periodStart($subscription)?->greaterThan($now) === true) {
                return 'not_started';
            }

            if ($subscription->plan === null) {
                return 'none';
            }
        }

        return $status;
    }

    public static function isEffective(Subscription $subscription, ?Carbon $now = null): bool
    {
        // A legacy explicit active subscription with no end date is an
        // indefinite assignment; trial periods always need an end date.
        return $subscription->tenant_id !== null && $subscription->plan !== null
            && in_array(self::status($subscription, $now), ['active', 'trialing'], true);
    }

    public static function current(Tenant $tenant): ?Plan
    {
        return self::effectiveSubscription($tenant)?->plan;
    }
}
