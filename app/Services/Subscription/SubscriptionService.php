<?php

namespace App\Services\Subscription;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Gói cước phía merchant.
 *
 * - Subscription chưa gắn tenant là gói "tài khoản" dùng trước khi tạo shop đầu tiên.
 * - Khi shop được cấp, gói chưa gắn được gắn tường minh vào đúng shop đó.
 * - Sau khi đã gắn, shop chỉ dùng đúng bản ghi của mình; không mượn/gia hạn chéo.
 * - Shop mới cần một gói chưa gắn mới (subscribe/plan) trước khi cấp.
 * - Hoá đơn phát sinh luôn ở trạng thái pending sandbox, không tự đánh dấu đã thu tiền.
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
            ->orderByDesc('id')
            ->first();

        if (! $subscription) {
            return null;
        }

        $this->advance($subscription);

        return $subscription->fresh('plan');
    }

    /**
     * Tài khoản còn bất kỳ gói hiệu lực nào (dùng cho hiển thị trạng thái tổng).
     */
    public function hasAccess(User $user): bool
    {
        foreach ($this->subscriptionsForUser($user) as $subscription) {
            $this->advance($subscription);

            if ($this->usable($subscription)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Có thể cấp thêm shop không? Cần đúng một gói chưa gắn tenant còn hiệu lực.
     * Gói đã gắn shop A không bao giờ được dùng để cấp shop B.
     */
    public function canProvisionStore(User $user): bool
    {
        return $this->usableUnassigned($user) !== null;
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
        $subscription = $this->latestUnassigned($user);

        if ($subscription !== null) {
            $this->advance($subscription);

            if ($this->usable($subscription)) {
                throw ValidationException::withMessages([
                    'subscription' => ['Tài khoản đang có gói cước hoạt động.'],
                ]);
            }
        }

        if ($subscription?->trial_ends_at !== null || ! $this->trialAvailable($user)) {
            throw ValidationException::withMessages([
                'subscription' => ['Tài khoản đã sử dụng gói dùng thử trước đó.'],
            ]);
        }

        $plan = $this->resolvePlan($planId);
        $startsAt = now();
        $trialEndsAt = $startsAt->copy()->addDays($this->trialDays());

        $subscription ??= new Subscription(['user_id' => $user->id, 'tenant_id' => null]);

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
        $subscription = $this->latestUnassigned($user);

        if ($subscription !== null) {
            $this->advance($subscription);

            if ($this->usable($subscription)) {
                throw ValidationException::withMessages([
                    'subscription' => ['Tài khoản đang có gói cước hoạt động.'],
                ]);
            }
        }

        $plan = $this->resolvePlan($planId);
        $startsAt = now();
        $endsAt = $startsAt->copy()->addMonthNoOverflow();

        $subscription ??= new Subscription(['user_id' => $user->id, 'tenant_id' => null]);

        $subscription->fill([
            'plan_id' => $plan->id,
            'status' => self::ACTIVE,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ])->save();

        // Chưa gắn tenant: hoá đơn sẽ phát sinh khi gắn shop đầu tiên.
        return $subscription->fresh('plan');
    }

    /**
     * Gắn tường minh gói chưa gắn tenant còn hiệu lực vào shop mới được cấp.
     * Không bao giờ lấy gói đã thuộc shop khác.
     */
    public function attachTenant(User $user, Tenant $tenant): ?Subscription
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($user, $tenant) {
            $subscription = Subscription::query()
                ->with('plan')
                ->where('user_id', $user->id)
                ->whereNull('tenant_id')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $subscription) {
                return null;
            }

            $this->advance($subscription);

            if (! $this->usable($subscription)) {
                return null;
            }

            $subscription->forceFill(['tenant_id' => $tenant->id])->save();

            if ($subscription->status === self::ACTIVE && $subscription->starts_at && $subscription->ends_at) {
                $this->recordInvoice(
                    $subscription,
                    $subscription->starts_at->copy(),
                    $subscription->ends_at->copy(),
                    'Kích hoạt cửa hàng '.$tenant->id,
                );
            }

            return $subscription->fresh('plan');
        });
    }

    /**
     * Chuyển trạng thái theo thời gian. Không tự động gia hạn gói trả phí:
     * hết kỳ thì hết hiệu lực cho đến khi hoá đơn được thanh toán/xác nhận.
     * Hết dùng thử có shop thì chuyển sang active kèm hoá đơn pending (chưa thu tiền).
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
            $subscription->forceFill(['status' => self::EXPIRED])->save();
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

    /**
     * @return Collection<int, Subscription>
     */
    private function subscriptionsForUser(User $user): Collection
    {
        return Subscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get();
    }

    private function latestUnassigned(User $user): ?Subscription
    {
        return Subscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->whereNull('tenant_id')
            ->orderByDesc('id')
            ->first();
    }

    private function usableUnassigned(User $user): ?Subscription
    {
        $subscriptions = Subscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->whereNull('tenant_id')
            ->orderByDesc('id')
            ->get();

        foreach ($subscriptions as $subscription) {
            $this->advance($subscription);

            if ($this->usable($subscription)) {
                return $subscription->fresh('plan');
            }
        }

        return null;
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

        $invoiceNumber = 'INV-'.$billingStart->format('Ym').'-'.Str::upper(Str::random(6));

        PlatformInvoice::create([
            'tenant_id' => $subscription->tenant_id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'invoice_number' => $invoiceNumber,
            'subtotal' => $plan->price,
            'discount_amount' => 0,
            'amount' => $plan->price,
            'currency' => (string) config('subscription.currency', 'VND'),
            'status' => 'pending',
            'payment_method' => null,
            'transaction_id' => null,
            'paid_at' => null,
            'expires_at' => now()->addDays(max(1, (int) config('platform.billing.invoice_expiry_days', 7))),
            'billing_start' => $billingStart->toDateString(),
            'billing_end' => $billingEnd->toDateString(),
            'environment' => 'sandbox',
            'notes' => $note,
        ]);
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
