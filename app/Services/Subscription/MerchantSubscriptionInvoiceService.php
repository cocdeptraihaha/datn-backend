<?php

namespace App\Services\Subscription;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\BillingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MerchantSubscriptionInvoiceService
{
    public const RENEWAL_INVOICE_TTL_MINUTES = 15;

    public function __construct(
        private readonly BillingService $billing,
        private readonly SubscriptionManager $subscriptions,
    ) {}

    /**
     * @return array{invoice: PlatformInvoice, status: int, message: string}
     */
    public function create(
        Tenant $tenant,
        Plan $plan,
        User $actor,
        ?int $renewalSubscriptionId,
        ?string $couponCode,
        ?string $notes,
        ?string $idempotencyKey,
    ): array {
        return DB::connection($this->centralConnection())->transaction(function () use (
            $tenant,
            $plan,
            $actor,
            $renewalSubscriptionId,
            $couponCode,
            $notes,
            $idempotencyKey,
        ) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            if ($idempotencyKey !== null) {
                $existingInvoice = PlatformInvoice::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingInvoice !== null) {
                    if ((string) $existingInvoice->tenant_id !== (string) $tenant->id
                        || (int) $existingInvoice->plan_id !== (int) $plan->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => ['Idempotency key đã dùng cho hoá đơn khác.'],
                        ]);
                    }

                    return [
                        'invoice' => $existingInvoice,
                        'status' => 200,
                        'message' => 'Invoice already exists for this idempotency key.',
                    ];
                }
            }

            $now = now();
            $effective = $this->effectiveLocked($tenant, $now);
            $latest = Subscription::query()
                ->where('tenant_id', $tenant->id)
                ->orderByDesc('id')
                ->first();

            if ($renewalSubscriptionId !== null) {
                if ($effective === null
                    || (int) $effective->id !== $renewalSubscriptionId
                    || (int) $effective->plan_id !== (int) $plan->id) {
                    throw ValidationException::withMessages([
                        'renewal_subscription_id' => ['Gói cước không còn là gói hiệu lực của cửa hàng cho lần gia hạn này.'],
                    ]);
                }

                $kind = 'renewal';
                $subscription = $effective;
            } elseif ($effective !== null && (int) $effective->plan_id === (int) $plan->id) {
                $kind = 'renewal';
                $subscription = $effective;
            } else {
                $kind = 'plan_change';
                $subscription = null;
            }

            if ($kind === 'renewal') {
                $start = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                    ? $subscription->ends_at->copy()
                    : $now->copy();
                $end = $this->subscriptions->periodEnd($start, $plan->interval);
                $billingStart = $start->toDateString();
                $billingEnd = $end->toDateString();

                $pending = $this->findReusableRenewal(
                    $tenant,
                    $plan,
                    $subscription,
                    $billingStart,
                    $billingEnd,
                    $now,
                );

                if ($pending !== null) {
                    return [
                        'invoice' => $pending,
                        'status' => 200,
                        'message' => 'Renewal invoice already pending for this billing period.',
                    ];
                }

                $invoice = $this->billing->createInvoice(
                    $tenant,
                    $plan->id,
                    (float) $plan->price,
                    $couponCode,
                    $subscription->id,
                    $notes,
                    $billingStart,
                    $billingEnd,
                    $actor,
                    $now->copy()->addMinutes(self::RENEWAL_INVOICE_TTL_MINUTES),
                    'renewal',
                    $subscription->id,
                    $idempotencyKey,
                );

                return [
                    'invoice' => $invoice,
                    'status' => 201,
                    'message' => 'Invoice created in sandbox mode.',
                ];
            }

            $start = $now->copy();
            $end = $this->subscriptions->periodEnd($start, $plan->interval);

            $invoice = $this->billing->createInvoice(
                $tenant,
                $plan->id,
                (float) $plan->price,
                $couponCode,
                null,
                $notes,
                $start->toDateString(),
                $end->toDateString(),
                $actor,
                null,
                'plan_change',
                $latest?->id,
                $idempotencyKey,
            );

            return [
                'invoice' => $invoice,
                'status' => 201,
                'message' => 'Invoice created in sandbox mode.',
            ];
        });
    }

    private function effectiveLocked(Tenant $tenant, Carbon $now): ?Subscription
    {
        Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', $now)
            ->update(['status' => 'expired']);

        $subscription = Subscription::query()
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
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            return null;
        }

        return $this->isEffective($subscription, $now) ? $subscription : null;
    }

    private function isEffective(Subscription $subscription, Carbon $now): bool
    {
        if ($subscription->status === 'trialing') {
            return $subscription->trial_ends_at === null || $subscription->trial_ends_at->greaterThan($now);
        }

        if ($subscription->status === 'active') {
            return $subscription->ends_at === null || $subscription->ends_at->greaterThan($now);
        }

        return false;
    }

    private function findReusableRenewal(
        Tenant $tenant,
        Plan $plan,
        Subscription $subscription,
        string $billingStart,
        string $billingEnd,
        Carbon $now,
    ): ?PlatformInvoice {
        return PlatformInvoice::query()
            ->where('tenant_id', $tenant->id)
            ->where('plan_id', $plan->id)
            ->where('subscription_id', $subscription->id)
            ->where('kind', 'renewal')
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->whereDate('billing_start', $billingStart)
            ->whereDate('billing_end', $billingEnd)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
