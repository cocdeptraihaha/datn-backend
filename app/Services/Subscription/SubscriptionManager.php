<?php

namespace App\Services\Subscription;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionManager
{
    public const EFFECTIVE_STATUSES = ['active', 'trialing', 'past_due', 'suspended'];

    public const ALLOWED_STATUSES = ['active', 'trialing', 'past_due', 'cancelled', 'suspended', 'expired'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function effective(Tenant $tenant): ?Subscription
    {
        $now = now();

        Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', $now)
            ->update(['status' => 'expired']);

        return Subscription::query()
            ->with('plan')
            ->where('tenant_id', $tenant->id)
            ->where(function ($query) use ($now) {
                $query->where(function ($trialing) use ($now) {
                    $trialing->where('status', 'trialing')
                        ->where(function ($date) use ($now) {
                            $date->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', $now);
                        });
                })->orWhere(function ($active) use ($now) {
                    $active->where('status', 'active')
                        ->where(function ($date) use ($now) {
                            $date->whereNull('ends_at')->orWhere('ends_at', '>', $now);
                        });
                });
            })
            ->orderByDesc('id')
            ->first();
    }

    public function history(Tenant $tenant): array
    {
        return Subscription::query()
            ->with('plan')
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Subscription $subscription) => $this->row($subscription))
            ->all();
    }

    public function assign(
        Tenant $tenant,
        Plan $plan,
        ?string $status = null,
        ?Carbon $startsAt = null,
        ?Carbon $endsAt = null,
        ?Carbon $trialEndsAt = null,
        ?string $requestKey = null,
        ?User $actor = null,
        ?string $reason = null,
    ): Subscription {
        $status ??= 'active';

        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => ['Trạng thái gói không hợp lệ.']]);
        }

        if ($plan->trashed()) {
            throw ValidationException::withMessages(['plan_id' => ['Gói đã bị xóa.']]);
        }

        return DB::connection($this->centralConnection())->transaction(function () use (
            $tenant,
            $plan,
            $status,
            $startsAt,
            $endsAt,
            $trialEndsAt,
            $requestKey,
            $actor,
            $reason,
        ) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            if ($requestKey !== null) {
                $existing = Subscription::query()->where('request_key', $requestKey)->first();

                if ($existing !== null) {
                    if ((string) $existing->tenant_id !== (string) $tenant->id) {
                        throw ValidationException::withMessages(['idempotency_key' => ['Idempotency key đã dùng cho cửa hàng khác.']]);
                    }

                    return $existing->load('plan');
                }
            }

            $current = Subscription::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', self::EFFECTIVE_STATUSES)
                ->lockForUpdate()
                ->get();

            $before = $current->map(fn (Subscription $item) => $item->only(['id', 'plan_id', 'status', 'ends_at']))->all();

            $now = now();
            $starts = $startsAt ?? $now;

            if ($status === 'trialing') {
                $trialEnds = $trialEndsAt ?? $endsAt;
                if ($trialEnds === null) {
                    $days = $plan->trial_days > 0 ? (int) $plan->trial_days : max(1, (int) config('subscription.trial_days', 7));
                    $trialEnds = $starts->copy()->addDays($days);
                }
                $ends = $endsAt ?? $trialEnds->copy();
            } else {
                $trialEnds = $trialEndsAt;
                $ends = $endsAt ?? $this->periodEnd($starts, $plan->interval);
            }

            foreach ($current as $item) {
                $item->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                ])->save();
            }

            $ownerId = UserTenant::query()
                ->where('tenant_id', $tenant->id)
                ->where('role', 'owner')
                ->value('user_id');

            $subscription = Subscription::create([
                'user_id' => $ownerId,
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => $status,
                'starts_at' => $starts,
                'ends_at' => $ends,
                'trial_ends_at' => $status === 'trialing' ? $trialEnds : null,
                'request_key' => $requestKey,
            ]);

            if ($actor !== null) {
                $this->audit->record(
                    $actor,
                    'tenant.subscription_assigned',
                    'tenant',
                    $tenant->id,
                    'success',
                    $reason,
                    [
                        'before' => $before,
                        'after' => ['subscription_id' => $subscription->id, 'plan_id' => $plan->id, 'status' => $status, 'ends_at' => $ends?->toIso8601String()],
                    ],
                );
            }

            return $subscription->load('plan');
        });
    }

    public function extendPeriod(Subscription $subscription, ?Carbon $from = null): Subscription
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($subscription, $from) {
            $locked = Subscription::query()->with('plan')->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages(['subscription' => ['Không thể gia hạn gói đã hủy.']]);
            }

            $plan = $locked->plan;
            $base = $from ?? ($locked->ends_at !== null && $locked->ends_at->isFuture() ? $locked->ends_at->copy() : now());
            $newEnd = $this->periodEnd($base, $plan?->interval ?? 'month');

            $locked->forceFill([
                'status' => $locked->status === 'trialing' ? 'active' : ($locked->status === 'expired' ? 'active' : $locked->status),
                'starts_at' => $locked->starts_at ?? $base,
                'ends_at' => $newEnd,
            ])->save();

            return $locked;
        });
    }

    public function cancel(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        $before = $subscription->only(['status', 'ends_at']);
        $subscription->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();

        $this->audit->record($actor, 'subscription.cancelled', 'subscription', $subscription->id, 'success', $reason, [
            'before' => $before,
            'after' => ['status' => 'cancelled', 'cancelled_at' => $subscription->cancelled_at?->toIso8601String()],
        ]);

        return $subscription->fresh('plan');
    }

    public function expire(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        $before = $subscription->only(['status', 'ends_at']);
        $subscription->forceFill(['status' => 'expired'])->save();

        $this->audit->record($actor, 'subscription.expired', 'subscription', $subscription->id, 'success', $reason, [
            'before' => $before,
            'after' => ['status' => 'expired'],
        ]);

        return $subscription->fresh('plan');
    }

    public function periodEnd(Carbon $start, string $interval): Carbon
    {
        return $interval === 'year'
            ? $start->copy()->addYearNoOverflow()
            : $start->copy()->addMonthNoOverflow();
    }

    public function row(Subscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'tenant_id' => $subscription->tenant_id,
            'user_id' => $subscription->user_id,
            'plan_id' => $subscription->plan_id,
            'status' => $subscription->status,
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'plan' => $subscription->plan ? [
                'id' => $subscription->plan->id,
                'name' => $subscription->plan->name,
                'slug' => $subscription->plan->slug,
                'price' => (string) $subscription->plan->price,
                'interval' => $subscription->plan->interval,
            ] : null,
        ];
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
