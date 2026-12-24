<?php

namespace App\Services\Subscription;

use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionRenewalReminderService
{
    public const REMINDER_TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const RENEWAL_WINDOW_DAYS = 7;

    private const RENEWAL_INTERVALS = ['month', 'year'];

    public function isEligible(Subscription $subscription): bool
    {
        if ($subscription->status !== SubscriptionService::ACTIVE) {
            return false;
        }

        if ($subscription->tenant_id === null || (string) $subscription->tenant_id === '') {
            return false;
        }

        if ($subscription->ends_at === null || $subscription->ends_at->lessThanOrEqualTo(now())) {
            return false;
        }

        $plan = $subscription->relationLoaded('plan')
            ? $subscription->plan
            : $subscription->plan()->first();

        if ($plan === null || $plan->trashed() || ! $plan->is_active) {
            return false;
        }

        if (! in_array($plan->interval, self::RENEWAL_INTERVALS, true)) {
            return false;
        }

        if ((float) $plan->price <= 0) {
            return false;
        }

        return ! Subscription::query()
            ->where('tenant_id', $subscription->tenant_id)
            ->where('id', '>', $subscription->id)
            ->exists();
    }

    public function isOwner(User $user, string $tenantId): bool
    {
        return UserTenant::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('role', 'owner')
            ->exists();
    }

    public function canManage(?Subscription $subscription, User $user, string $tenantId): bool
    {
        if ($subscription === null || (string) $subscription->tenant_id !== $tenantId) {
            return false;
        }

        if (! $this->isEligible($subscription)) {
            return false;
        }

        return $this->isOwner($user, $tenantId);
    }

    public function updateRenewalReminders(
        Tenant $tenant,
        int $subscriptionId,
        bool $enabled,
        User $actor,
    ): Subscription {
        if (! $this->isOwner($actor, (string) $tenant->id)) {
            throw new AuthorizationException('Forbidden: chỉ chủ cửa hàng mới được thay đổi nhắc gia hạn.');
        }

        return DB::connection($this->centralConnection())->transaction(function () use ($tenant, $subscriptionId, $enabled) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            $subscription = Subscription::query()
                ->with('plan')
                ->where('tenant_id', $tenant->id)
                ->whereKey($subscriptionId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null) {
                throw ValidationException::withMessages([
                    'subscription_id' => ['Gói cước không thuộc cửa hàng hiện tại.'],
                ]);
            }

            if (! $this->isEligible($subscription)) {
                throw ValidationException::withMessages([
                    'subscription_id' => ['Chỉ gói trả phí đang hoạt động của cửa hàng hiện tại mới có thể thay đổi nhắc gia hạn.'],
                ]);
            }

            $subscription->forceFill(['renewal_reminders_enabled' => $enabled])->save();

            return $subscription->fresh('plan');
        });
    }

    /**
     * @return array{days_left: int, milestone_days: int, ends_at: string}|null
     */
    public function reminderFor(Subscription $subscription): ?array
    {
        if (! $subscription->renewal_reminders_enabled || ! $this->isEligible($subscription)) {
            return null;
        }

        $timezone = self::REMINDER_TIMEZONE;
        $today = now($timezone)->startOfDay();
        $endsDate = $subscription->ends_at->copy()->timezone($timezone)->startOfDay();
        $daysLeft = intdiv($endsDate->getTimestamp() - $today->getTimestamp(), 86400);

        if ($daysLeft < 0 || $daysLeft > self::RENEWAL_WINDOW_DAYS) {
            return null;
        }

        $milestone = match (true) {
            $daysLeft >= 4 => 7,
            $daysLeft >= 2 => 3,
            default => 1,
        };

        return [
            'days_left' => $daysLeft,
            'milestone_days' => $milestone,
            'ends_at' => $subscription->ends_at->toIso8601String(),
        ];
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
