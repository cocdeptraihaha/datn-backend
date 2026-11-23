<?php

namespace App\Services\Subscription;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Nguồn sự thật phía server cho gói cước của tài khoản.
 *
 * Mỗi tài khoản có tối đa một bản ghi subscription (bản ghi được tái sử dụng
 * qua các lần dùng thử/đăng ký/gia hạn). Cho đến khi tạo cửa hàng đầu tiên,
 * subscription chỉ gắn với user; tenant_id được gắn sau đó.
 *
 * Thanh toán được mô phỏng: các kỳ gia hạn sinh PlatformInvoice trạng thái
 * "paid" thay vì gọi cổng thanh toán thật.
 */
class SubscriptionService
{
    public const TRIALING = 'trialing';

    public const ACTIVE = 'active';

    public const EXPIRED = 'expired';

    public function current(User $user): ?Subscription
    {
        $subscription = Subscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        if (! $subscription) {
            return null;
        }

        $this->advance($subscription);

        return $subscription->fresh('plan');
    }

    public function hasAccess(User $user): bool
    {
        $subscription = $this->current($user);

        return $subscription !== null && $this->usable($subscription);
    }

    public function status(?Subscription $subscription): string
    {
        return $subscription?->status ?? 'none';
    }

    public function trialAvailable(User $user): bool
    {
        return ! Subscription::query()
            ->where('user_id', $user->id)
            ->whereNotNull('trial_ends_at')
            ->exists();
    }

    public function daysRemaining(?Subscription $subscription): ?int
    {
        if (! $subscription) {
            return null;
        }

        $date = $subscription->status === self::TRIALING
            ? $subscription->trial_ends_at
            : $subscription->ends_at;

        if (! $date) {
            return null;
        }

        return (int) max(0, ceil(now()->diffInDays($date, false)));
    }

    public function startTrial(User $user, ?int $planId = null): Subscription
    {
        $subscription = $this->current($user);

        if ($subscription && $this->usable($subscription)) {
            throw ValidationException::withMessages([
                'subscription' => ['Tài khoản đang có gói cước hoạt động.'],
            ]);
        }

        if ($subscription?->trial_ends_at !== null || ! $this->trialAvailable($user)) {
            throw ValidationException::withMessages([
                'subscription' => ['Tài khoản đã sử dụng gói dùng thử trước đó.'],
            ]);
        }

        $plan = $this->resolvePlan($planId);
        $startsAt = now();
        $trialEndsAt = $startsAt->copy()->addDays($this->trialDays());

        $subscription ??= new Subscription(['user_id' => $user->id]);

        $subscription->fill([
            'plan_id' => $plan->id,
            'status' => self::TRIALING,
            'starts_at' => $startsAt,
            'trial_ends_at' => $trialEndsAt,
            'ends_at' => $trialEndsAt->copy(),
        ])->save();

        return $subscription->fresh('plan');
    }

    public function subscribe(User $user, ?int $planId = null): Subscription
    {
        $subscription = $this->current($user);

        if ($subscription && $this->usable($subscription)) {
            throw ValidationException::withMessages([
                'subscription' => ['Tài khoản đang có gói cước hoạt động.'],
            ]);
        }

        $plan = $this->resolvePlan($planId);
        $startsAt = now();
        $endsAt = $startsAt->copy()->addMonthNoOverflow();

        $subscription ??= new Subscription(['user_id' => $user->id]);

        $subscription->fill([
            'plan_id' => $plan->id,
            'status' => self::ACTIVE,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ])->save();

        $this->recordInvoice($subscription, $startsAt, $endsAt, 'Đăng ký gói '.$plan->name);

        return $subscription->fresh('plan');
    }

    /**
     * Gắn cửa hàng đầu tiên vào gói cước và ghi nhận hoá đơn cho kỳ hiện tại
     * nếu gói đã trả phí (gói dùng thử chưa phát sinh hoá đơn).
     */
    public function attachTenant(User $user, Tenant $tenant): ?Subscription
    {
        $subscription = $this->current($user);

        if (! $subscription) {
            return null;
        }

        if (! $subscription->tenant_id) {
            $subscription->forceFill(['tenant_id' => $tenant->id])->save();
        }

        if ($subscription->status === self::ACTIVE && $subscription->starts_at && $subscription->ends_at) {
            $this->recordInvoice(
                $subscription,
                $subscription->starts_at->copy(),
                $subscription->ends_at->copy(),
                'Kích hoạt cửa hàng '.$tenant->id,
            );
        }

        return $subscription->fresh('plan');
    }

    /**
     * Chuyển trạng thái theo thời gian: hết dùng thử thì chuyển sang trả phí
     * (nếu đã có cửa hàng), gói trả phí hết kỳ thì tự gia hạn theo tháng.
     */
    public function advance(Subscription $subscription): Subscription
    {
        $now = now();

        if ($subscription->status === self::TRIALING
            && $subscription->trial_ends_at !== null
            && $subscription->trial_ends_at->lessThanOrEqualTo($now)) {
            if (! $subscription->tenant_id) {
                $subscription->forceFill(['status' => self::EXPIRED])->save();

                return $subscription;
            }

            $startsAt = $subscription->trial_ends_at->copy();
            $endsAt = $startsAt->copy()->addMonthNoOverflow();

            $subscription->forceFill([
                'status' => self::ACTIVE,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ])->save();

            $this->recordInvoice($subscription, $startsAt, $endsAt, 'Chuyển từ dùng thử sang gói trả phí');

            return $subscription;
        }

        if ($subscription->status === self::ACTIVE
            && $subscription->ends_at !== null
            && $subscription->ends_at->lessThanOrEqualTo($now)) {
            if (! $subscription->tenant_id) {
                $subscription->forceFill(['status' => self::EXPIRED])->save();

                return $subscription;
            }

            // Gia hạn tự động theo tháng; giới hạn số vòng để tránh dữ liệu
            // lỗi thời gian gây vòng lặp vô hạn.
            $periods = 0;
            while ($subscription->ends_at->lessThanOrEqualTo($now) && $periods < 60) {
                $startsAt = $subscription->ends_at->copy();
                $endsAt = $startsAt->copy()->addMonthNoOverflow();

                $subscription->forceFill([
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ])->save();

                $this->recordInvoice($subscription, $startsAt, $endsAt, 'Gia hạn tự động');
                $periods++;
            }
        }

        return $subscription;
    }

    private function usable(Subscription $subscription): bool
    {
        if (! in_array($subscription->status, [self::TRIALING, self::ACTIVE], true)) {
            return false;
        }

        $date = $subscription->status === self::TRIALING
            ? $subscription->trial_ends_at
            : $subscription->ends_at;

        return $date === null || $date->isFuture();
    }

    private function resolvePlan(?int $planId): Plan
    {
        if ($planId !== null) {
            return Plan::query()
                ->whereKey($planId)
                ->where('is_active', true)
                ->firstOrFail();
        }

        $slug = config('subscription.default_plan_slug');
        $plan = $slug
            ? Plan::query()->where('slug', $slug)->where('is_active', true)->first()
            : null;

        $plan ??= Plan::query()
            ->where('is_active', true)
            ->where('interval', 'month')
            ->orderBy('price')
            ->first();

        $plan ??= Plan::query()->where('is_active', true)->orderBy('price')->first();

        if (! $plan) {
            throw new RuntimeException('Chưa có gói cước nào đang hoạt động.');
        }

        return $plan;
    }

    private function trialDays(): int
    {
        return max(1, (int) config('subscription.trial_days', 7));
    }

    private function recordInvoice(
        Subscription $subscription,
        Carbon $billingStart,
        Carbon $billingEnd,
        string $note,
    ): void {
        if (! $subscription->tenant_id || ! $subscription->plan_id) {
            return;
        }

        $plan = $subscription->relationLoaded('plan')
            ? $subscription->plan
            : Plan::query()->find($subscription->plan_id);

        if (! $plan) {
            return;
        }

        $alreadyInvoiced = PlatformInvoice::query()
            ->where('tenant_id', $subscription->tenant_id)
            ->where('plan_id', $subscription->plan_id)
            ->where('billing_start', $billingStart->toDateString())
            ->where('billing_end', $billingEnd->toDateString())
            ->exists();

        if ($alreadyInvoiced) {
            return;
        }

        PlatformInvoice::create([
            'tenant_id' => $subscription->tenant_id,
            'plan_id' => $subscription->plan_id,
            'invoice_number' => 'INV-'.$billingStart->format('Ym').'-'.Str::upper(Str::random(6)),
            'amount' => $plan->price,
            'status' => 'paid',
            'payment_method' => 'simulated',
            'transaction_id' => 'SIM-'.Str::upper(Str::random(10)),
            'paid_at' => now(),
            'billing_start' => $billingStart->toDateString(),
            'billing_end' => $billingEnd->toDateString(),
            'notes' => $note,
        ]);
    }
}
