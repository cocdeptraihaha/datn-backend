<?php

namespace App\Services\Platform;

use App\Exceptions\RenewalPreviewConflict;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasGatewayEvent;
use App\Models\SaasPaymentReconciliation;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Subscription\SubscriptionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BillingService
{
    private const PAYMENT_EVENT_TYPES = ['invoice.paid', 'payment.succeeded', 'invoice.payment_succeeded'];

    private const REFUND_EVENT_TYPES = ['invoice.refunded', 'refund.succeeded'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SubscriptionManager $subscriptions,
    ) {}

    public function createInvoice(
        Tenant $tenant,
        ?int $planId,
        ?float $amount,
        ?string $couponCode,
        ?int $subscriptionId,
        ?string $notes,
        ?string $billingStart,
        ?string $billingEnd,
        User $actor,
        ?Carbon $expiresAt = null,
        string $kind = 'manual',
        ?int $sourceSubscriptionId = null,
        ?string $idempotencyKey = null,
    ): PlatformInvoice {
        $this->assertSandboxEnvironment();

        return DB::connection($this->centralConnection())->transaction(function () use (
            $tenant,
            $planId,
            $amount,
            $couponCode,
            $subscriptionId,
            $notes,
            $billingStart,
            $billingEnd,
            $actor,
            $expiresAt,
            $kind,
            $sourceSubscriptionId,
            $idempotencyKey,
        ) {
            if ($idempotencyKey !== null) {
                $existingInvoice = PlatformInvoice::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existingInvoice !== null) {
                    if ((string) $existingInvoice->tenant_id !== (string) $tenant->id
                        || ($planId !== null && (int) $existingInvoice->plan_id !== (int) $planId)) {
                        throw ValidationException::withMessages(['idempotency_key' => ['Idempotency key đã dùng cho hoá đơn khác.']]);
                    }

                    return $existingInvoice;
                }
            }

            $plan = $planId ? Plan::query()->withTrashed()->findOrFail($planId) : null;
            $subtotal = $amount ?? ($plan ? (float) $plan->price : 0.0);

            if ($subtotal < 0) {
                throw ValidationException::withMessages(['amount' => ['Số tiền không hợp lệ.']]);
            }

            $discount = 0.0;
            $coupon = null;

            if ($couponCode !== null && $couponCode !== '') {
                $coupon = Coupon::query()->where('code', Str::upper(trim($couponCode)))->lockForUpdate()->first();

                if ($coupon === null) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá không tồn tại.']]);
                }

                if (! $coupon->is_active) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá đã bị tắt.']]);
                }

                $now = now();
                if ($coupon->starts_at !== null && $coupon->starts_at->isAfter($now)) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá chưa có hiệu lực.']]);
                }
                if ($coupon->expires_at !== null && $coupon->expires_at->isBefore($now)) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá đã hết hạn.']]);
                }
                if ($coupon->max_redemptions !== null && $coupon->redeemed_count >= $coupon->max_redemptions) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá đã hết lượt sử dụng.']]);
                }

                if ($coupon->plan_id !== null && ($plan === null || (int) $plan->id !== (int) $coupon->plan_id)) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá không áp dụng cho gói này.']]);
                }

                if ($coupon->billing_interval !== null && ($plan === null || $plan->interval !== $coupon->billing_interval)) {
                    throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá không áp dụng cho chu kỳ thanh toán này.']]);
                }

                if ($coupon->max_redemptions_per_tenant !== null) {
                    $usedByTenant = CouponRedemption::query()
                        ->where('coupon_id', $coupon->id)
                        ->where('tenant_id', $tenant->id)
                        ->count();

                    if ($usedByTenant >= $coupon->max_redemptions_per_tenant) {
                        throw ValidationException::withMessages(['coupon_code' => ['Mã giảm giá đã hết lượt sử dụng cho cửa hàng này.']]);
                    }
                }

                $discount = $coupon->discount_type === 'percent'
                    ? round($subtotal * ((float) $coupon->value / 100), 2)
                    : (float) $coupon->value;
                $discount = min(max(0.0, $discount), $subtotal);
            }

            $total = round($subtotal - $discount, 2);
            $expires = $expiresAt ?? now()->addMinutes(max(1, (int) config('platform.billing.invoice_expiry_minutes', 15)));

            $invoice = PlatformInvoice::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan?->id,
                'subscription_id' => $subscriptionId,
                'source_subscription_id' => $sourceSubscriptionId,
                'idempotency_key' => $idempotencyKey,
                'kind' => $kind,
                'invoice_number' => $this->nextInvoiceNumber(),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'amount' => $total,
                'status' => 'pending',
                'currency' => (string) config('subscription.currency', 'VND'),
                'coupon_code' => $coupon?->code,
                'environment' => 'sandbox',
                'expires_at' => $expires,
                'billing_start' => $billingStart,
                'billing_end' => $billingEnd,
                'notes' => $notes,
            ]);

            if ($coupon !== null) {
                $coupon->increment('redeemed_count');
                CouponRedemption::create([
                    'coupon_id' => $coupon->id,
                    'tenant_id' => $tenant->id,
                    'platform_invoice_id' => $invoice->id,
                    'amount' => $discount,
                    'created_at' => now(),
                ]);
            }

            $this->audit->record($actor, 'invoice.created', 'platform_invoice', $invoice->id, 'success', null, [
                'tenant_id' => $tenant->id,
                'amount' => (string) $invoice->amount,
                'discount' => (string) $invoice->discount_amount,
                'coupon' => $invoice->coupon_code,
                'expires_at' => $invoice->expires_at?->toIso8601String(),
                'environment' => 'sandbox',
            ]);

            return $invoice;
        });
    }

    public function cancelInvoice(PlatformInvoice $invoice, User $actor): PlatformInvoice
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($invoice, $actor) {
            $locked = PlatformInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['invoice' => ['Chỉ hoá đơn đang chờ thanh toán mới có thể hủy.']]);
            }

            if ($locked->expires_at === null || $locked->effectiveStatus() === 'expired') {
                throw ValidationException::withMessages(['invoice' => ['Hoá đơn không còn trong thời hạn thanh toán.']]);
            }

            $before = $locked->only(['status']);

            $locked->forceFill(['status' => 'cancelled'])->save();

            $this->audit->record($actor, 'invoice.cancelled', 'platform_invoice', $locked->id, 'success', null, [
                'before' => $before,
                'after' => ['status' => 'cancelled'],
            ]);

            return $locked->fresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentInstructions(PlatformInvoice $invoice): array
    {
        $this->assertSandboxEnvironment();

        if ($invoice->status !== 'pending') {
            throw ValidationException::withMessages(['invoice' => ['Chỉ hoá đơn đang chờ mới có hướng dẫn thanh toán.']]);
        }

        if ($invoice->expires_at === null) {
            throw ValidationException::withMessages(['invoice' => ['Hoá đơn thiếu thời hạn thanh toán.']]);
        }

        if ($invoice->expires_at->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['invoice' => ['Hoá đơn đã hết hạn thanh toán.']]);
        }

        $bank = (array) config('platform.billing.vietqr', []);

        foreach (['bank_bin', 'account_number', 'account_holder'] as $field) {
            if (empty($bank[$field])) {
                throw new RuntimeException('Tài khoản ngân hàng sandbox cho VietQR chưa được cấu hình.');
            }
        }

        $reference = (string) $invoice->invoice_number;
        $amount = (string) $invoice->amount;
        $base = rtrim((string) ($bank['base_url'] ?? 'https://img.vietqr.io/image'), '/');
        $template = (string) ($bank['template'] ?? 'compact2');
        $query = http_build_query([
            'amount' => $amount,
            'addInfo' => $reference,
            'accountName' => (string) $bank['account_holder'],
        ], '', '&', PHP_QUERY_RFC3986);
        $qrUrl = $base.'/'.rawurlencode((string) $bank['bank_bin']).'-'.rawurlencode((string) $bank['account_number']).'-'.rawurlencode($template).'.png?'.$query;

        return [
            'environment' => 'sandbox',
            'amount' => $amount,
            'currency' => $invoice->currency ?: 'VND',
            'reference' => $reference,
            'expires_at' => $invoice->expires_at->toIso8601String(),
            'qr_url' => $qrUrl,
            'bank' => [
                'bank_bin' => (string) $bank['bank_bin'],
                'bank_name' => $bank['bank_name'] ?? null,
                'account_number' => (string) $bank['account_number'],
                'account_holder' => (string) $bank['account_holder'],
            ],
            'transfer_content' => $reference,
            'note' => 'Chuyển khoản đúng số tiền và nội dung. Hoá đơn chỉ được ghi nhận khi nhận đủ tiền qua webhook sandbox đã xác thực.',
        ];
    }

    public function invoiceEligibleForSandboxPayment(PlatformInvoice $invoice): bool
    {
        $result = $this->verifyIncomingPayment($invoice, [
            'reference' => (string) $invoice->invoice_number,
            'amount' => (string) $invoice->amount,
            'currency' => strtoupper((string) ($invoice->currency ?: 'VND')),
            'environment' => 'sandbox',
        ]);

        return $result['ok'];
    }

    /**
     * @return array{invoice: PlatformInvoice, transaction: ?SaasTransaction}
     */
    public function payInvoiceSandbox(PlatformInvoice $invoice, User $actor, ?string $idempotencyKey = null, array $payload = []): array
    {
        $result = DB::connection($this->centralConnection())->transaction(function () use ($invoice, $actor, $idempotencyKey, $payload) {
            $locked = PlatformInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $existing = $this->idempotentTransaction($idempotencyKey);
            if ($existing !== null) {
                return ['paid' => ['invoice' => $locked->fresh(), 'transaction' => $existing]];
            }

            if ($locked->status === 'paid') {
                return ['paid' => ['invoice' => $locked, 'transaction' => null]];
            }

            $verification = $this->verifyIncomingPayment($locked, $payload);

            if (! $verification['ok']) {
                return [
                    'failed' => [
                        'invoice' => $locked,
                        'issue' => (string) $verification['issue'],
                        'received_cents' => $verification['received_cents'],
                        'payload' => $payload,
                    ],
                ];
            }

            return ['paid' => $this->settleVerifiedPayment($locked, $actor, $idempotencyKey, $payload)];
        });

        if (isset($result['failed'])) {
            $failure = $result['failed'];
            $this->recordReconciliation(
                'sepay_sandbox',
                $idempotencyKey,
                $failure['invoice'],
                $failure['payload'],
                $failure['issue'],
                $failure['received_cents'],
            );

            throw ValidationException::withMessages([
                'payment' => [$this->issueMessage($failure['issue'])],
            ]);
        }

        return $result['paid'];
    }

    public function refundInvoice(
        PlatformInvoice $invoice,
        float $amount,
        User $actor,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): array {
        $this->assertSandboxEnvironment();

        return DB::connection($this->centralConnection())->transaction(function () use ($invoice, $amount, $actor, $reason, $idempotencyKey) {
            $locked = PlatformInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $existing = $this->idempotentTransaction($idempotencyKey);
            if ($existing !== null) {
                return ['invoice' => $locked->fresh(), 'transaction' => $existing];
            }

            if ($locked->status !== 'paid') {
                throw ValidationException::withMessages(['invoice' => ['Chỉ hoàn phí hóa đơn đã thanh toán.']]);
            }

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => ['Số tiền hoàn phải lớn hơn 0.']]);
            }

            $paid = (float) $locked->amount;
            $alreadyRefunded = (float) $locked->refunded_amount;

            if (round($alreadyRefunded + $amount, 2) > round($paid, 2)) {
                throw ValidationException::withMessages(['amount' => ['Tổng hoàn phí không được vượt quá số đã thu.']]);
            }

            $transaction = SaasTransaction::create([
                'tenant_id' => $locked->tenant_id,
                'platform_invoice_id' => $locked->id,
                'subscription_id' => $locked->subscription_id,
                'type' => 'refund',
                'gateway' => (string) config('services.sepay_saas.gateway', 'sepay_sandbox'),
                'status' => 'succeeded',
                'amount' => round($amount, 2),
                'currency' => $locked->currency ?: 'VND',
                'external_id' => 'SBX-RF-'.Str::upper(Str::random(10)),
                'idempotency_key' => $idempotencyKey,
                'payload' => $this->audit->redact(['reason' => $reason, 'environment' => 'sandbox']),
                'environment' => 'sandbox',
            ]);

            $locked->forceFill([
                'refunded_amount' => round($alreadyRefunded + $amount, 2),
            ])->save();

            $this->audit->record($actor, 'invoice.refunded', 'platform_invoice', $locked->id, 'success', $reason, [
                'amount' => (string) $transaction->amount,
                'refunded_total' => (string) $locked->refunded_amount,
            ]);

            return ['invoice' => $locked->fresh(), 'transaction' => $transaction];
        });
    }

    public function renewalPreview(Subscription $subscription): array
    {
        $current = Subscription::query()->with('plan')->findOrFail($subscription->id);
        $context = $this->renewalContext($current, false);

        return [
            'billing_start' => $context['billing_start'],
            'billing_end' => $context['billing_end'],
            'amount' => $context['amount'],
            'preview_token' => $context['preview_token'],
            'invoices' => array_map(fn (PlatformInvoice $invoice) => [
                'id' => (int) $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'amount' => (string) $invoice->amount,
                'billing_start' => $invoice->billing_start?->toDateString(),
                'billing_end' => $invoice->billing_end?->toDateString(),
            ], $context['invoices']),
        ];
    }

    public function renewSubscription(
        Subscription $subscription,
        User $actor,
        ?string $idempotencyKey = null,
        ?string $previewToken = null,
    ): array {
        return DB::connection($this->centralConnection())->transaction(function () use ($subscription, $actor, $idempotencyKey, $previewToken) {
            $replay = $this->idempotentRenewalReplay($subscription, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            $locked = Subscription::query()->with('plan')->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            $replay = $this->idempotentRenewalReplay($locked, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages(['subscription' => ['Không thể gia hạn gói đã hủy.']]);
            }

            if ($locked->plan === null) {
                throw ValidationException::withMessages(['subscription' => ['Gói của đăng ký không còn tồn tại.']]);
            }

            $context = $this->renewalContext($locked, true);
            $this->assertRenewalPreviewToken($context, $previewToken);
            $tenant = Tenant::query()->findOrFail($locked->tenant_id);

            $invoice = $this->createInvoice(
                $tenant,
                $locked->plan_id,
                (float) $locked->plan->price,
                null,
                $locked->id,
                'Gia hạn gói '.$locked->plan->name,
                $context['billing_start'],
                $context['billing_end'],
                $actor,
            );

            $paid = $this->payInvoiceSandbox($invoice, $actor, $idempotencyKey, [
                'source' => 'renewal',
                'amount' => (string) $invoice->amount,
                'reference' => $invoice->invoice_number,
                'environment' => 'sandbox',
            ]);

            $paidInvoice = $paid['invoice'];
            $paidTransaction = $paid['transaction'];

            if ((int) $paidInvoice->id !== (int) $invoice->id
                || $paidInvoice->status !== 'paid'
                || $paidTransaction === null
                || (int) $paidTransaction->platform_invoice_id !== (int) $invoice->id
                || (string) $paidTransaction->tenant_id !== (string) $invoice->tenant_id
                || (int) $paidTransaction->subscription_id !== (int) $invoice->subscription_id
                || $paidTransaction->type !== 'payment'
                || $paidTransaction->status !== 'succeeded') {
                throw ValidationException::withMessages(['payment' => ['Không thể xác minh thanh toán gia hạn.']]);
            }

            $cancelledInvoiceIds = [];

            foreach ($context['invoices'] as $candidate) {
                $cancelledInvoiceIds[] = (int) $this->cancelInvoice($candidate, $actor)->id;
            }

            $this->audit->record($actor, 'subscription.renewed', 'subscription', $locked->id, 'success', null, [
                'subscription_id' => (int) $locked->id,
                'tenant_id' => (string) $locked->tenant_id,
                'invoice_id' => (int) $paid['invoice']->id,
                'transaction_id' => $paidTransaction->id,
                'billing_start' => $context['billing_start'],
                'billing_end' => $context['billing_end'],
                'amount' => (string) $paid['invoice']->amount,
                'cancelled_invoice_ids' => $cancelledInvoiceIds,
            ]);

            return [
                'invoice' => $paid['invoice'],
                'transaction' => $paid['transaction'],
                'subscription' => $subscription->fresh('plan'),
            ];
        });
    }

    /**
     * @return array{invoice: PlatformInvoice, transaction: SaasTransaction, subscription: Subscription}|null
     */
    private function idempotentRenewalReplay(Subscription $subscription, ?string $idempotencyKey): ?array
    {
        if ($idempotencyKey === null) {
            return null;
        }

        $existing = SaasTransaction::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing === null) {
            return null;
        }

        $invoice = $existing->platform_invoice_id === null
            ? null
            : PlatformInvoice::query()->find($existing->platform_invoice_id);

        $matches = $existing->type === 'payment'
            && $existing->status === 'succeeded'
            && (string) $existing->tenant_id === (string) $subscription->tenant_id
            && (int) $existing->subscription_id === (int) $subscription->id
            && ($existing->payload['source'] ?? null) === 'renewal'
            && $invoice !== null
            && $invoice->status === 'paid'
            && (string) $invoice->tenant_id === (string) $subscription->tenant_id
            && (int) $invoice->subscription_id === (int) $subscription->id;

        if (! $matches) {
            throw ValidationException::withMessages(['idempotency_key' => ['Idempotency key đã dùng cho giao dịch khác.']]);
        }

        return ['invoice' => $invoice, 'transaction' => $existing, 'subscription' => $subscription->fresh('plan')];
    }

    /**
     * @param  array{billing_start: string, billing_end: string, amount: string, preview_token: string, invoices: array<int, PlatformInvoice>}  $context
     */
    private function assertRenewalPreviewToken(array $context, ?string $previewToken): void
    {
        if ($previewToken !== null && hash_equals($context['preview_token'], $previewToken)) {
            return;
        }

        if ($context['invoices'] === []) {
            if ($previewToken === null) {
                return;
            }

            throw new RenewalPreviewConflict(
                'Bản xem trước gia hạn đã thay đổi. Vui lòng tải lại xem trước và xác nhận lại.',
                'renewal_preview_stale',
            );
        }

        if ($previewToken === null) {
            throw new RenewalPreviewConflict(
                'Có hoá đơn gia hạn đang chờ trong chu kỳ mới. Vui lòng xem trước và xác nhận gia hạn.',
                'renewal_preview_required',
            );
        }

        throw new RenewalPreviewConflict(
            'Bản xem trước gia hạn đã thay đổi. Vui lòng tải lại xem trước và xác nhận lại.',
            'renewal_preview_stale',
        );
    }

    /**
     * @return array{billing_start: string, billing_end: string, amount: string, preview_token: string, invoices: array<int, PlatformInvoice>}
     */
    private function renewalContext(Subscription $subscription, bool $lockCandidates): array
    {
        $plan = $subscription->plan;

        if ($plan === null) {
            throw ValidationException::withMessages(['subscription' => ['Gói của đăng ký không còn tồn tại.']]);
        }

        $start = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
            ? $subscription->ends_at->copy()
            : now();
        $end = $this->subscriptions->periodEnd($start, $plan->interval);

        $billingStart = $start->toDateString();
        $billingEnd = $end->toDateString();
        $amount = number_format((float) $plan->price, 2, '.', '');

        $query = PlatformInvoice::query()
            ->where('tenant_id', $subscription->tenant_id)
            ->where('plan_id', $subscription->plan_id)
            ->where('subscription_id', $subscription->id)
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('kind', 'renewal')
            ->whereNotNull('billing_start')
            ->whereNotNull('billing_end')
            ->whereColumn('billing_start', '<', 'billing_end')
            ->whereDate('billing_start', '>=', $billingStart)
            ->whereDate('billing_end', '<=', $billingEnd)
            ->orderBy('id');

        if ($lockCandidates) {
            $query->lockForUpdate();
        }

        $invoices = $query->get()->all();

        return [
            'billing_start' => $billingStart,
            'billing_end' => $billingEnd,
            'amount' => $amount,
            'preview_token' => $this->renewalPreviewToken($subscription, $billingStart, $billingEnd, $amount, $invoices),
            'invoices' => $invoices,
        ];
    }

    /**
     * @param  array<int, PlatformInvoice>  $invoices
     */
    private function renewalPreviewToken(
        Subscription $subscription,
        string $billingStart,
        string $billingEnd,
        string $amount,
        array $invoices,
    ): string {
        $candidates = array_map(fn (PlatformInvoice $invoice) => [
            'id' => (int) $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'billing_start' => $invoice->billing_start?->toDateString(),
            'billing_end' => $invoice->billing_end?->toDateString(),
            'amount' => (string) $invoice->amount,
        ], $invoices);

        usort($candidates, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        $payload = [
            'subscription_id' => (int) $subscription->id,
            'tenant_id' => (string) $subscription->tenant_id,
            'plan_id' => isset($subscription->getAttributes()['plan_id']) ? (int) $subscription->plan_id : null,
            'ends_at' => $subscription->ends_at?->toDateTimeString(),
            'billing_start' => $billingStart,
            'billing_end' => $billingEnd,
            'amount' => $amount,
            'invoices' => $candidates,
        ];

        return hash_hmac('sha256', (string) json_encode($payload), (string) config('app.key'));
    }

    /**
     * Apply a sandbox provider event idempotently. Duplicate or out-of-order
     * events, under/over payments and invalid references never record money or
     * extend a subscription; they stay unpaid and are queued for reconciliation.
     *
     * @return array{outcome: string, event: SaasGatewayEvent}
     */
    public function applyGatewayEvent(string $provider, string $eventId, string $type, array $payload, ?User $actor = null): array
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($provider, $eventId, $type, $payload, $actor) {
            $existing = SaasGatewayEvent::query()->where('provider', $provider)->where('event_id', $eventId)->first();

            if ($existing !== null) {
                return ['outcome' => 'duplicate', 'event' => $existing];
            }

            $invoiceId = isset($payload['invoice_id']) ? (int) $payload['invoice_id'] : null;
            $invoice = null;

            if ($invoiceId) {
                $invoice = PlatformInvoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
            } elseif (is_string($payload['reference'] ?? null) && $payload['reference'] !== '') {
                $invoice = PlatformInvoice::query()->where('invoice_number', $payload['reference'])->lockForUpdate()->first();
            }

            $event = SaasGatewayEvent::create([
                'provider' => $provider,
                'event_id' => $eventId,
                'type' => $type,
                'platform_invoice_id' => $invoice->id ?? $invoiceId,
                'payload' => $this->audit->redact($payload),
                'processed_at' => now(),
            ]);

            $outcome = 'ignored_unknown_invoice';
            $systemActor = $actor ?? $this->systemActor();

            if ($invoice !== null) {
                if (in_array($type, self::PAYMENT_EVENT_TYPES, true)) {
                    if ($invoice->status === 'paid') {
                        $outcome = $invoice->refunded_amount > 0 ? 'out_of_order_ignored' : 'duplicate_payment';
                    } elseif ($invoice->status !== 'pending') {
                        $outcome = 'state_invalid';
                        $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, null);
                    } else {
                        $verification = $this->verifyIncomingPayment($invoice, $payload);

                        if (! $verification['ok']) {
                            $outcome = (string) $verification['issue'];
                            $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, $verification['received_cents']);
                        } else {
                            $settled = $this->settleVerifiedPayment($invoice, $systemActor, 'event:'.$provider.':'.$eventId, $payload);
                            $outcome = $settled['invoice']->status === 'paid' ? 'processed' : 'state_invalid';
                        }
                    }
                } elseif (in_array($type, self::REFUND_EVENT_TYPES, true)) {
                    $environmentIssue = $this->environmentIssue($payload);

                    if ($environmentIssue !== null) {
                        $outcome = $environmentIssue;
                        $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, null);
                    } elseif ($invoice->status !== 'paid') {
                        $outcome = 'out_of_order_unpaid';
                        $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, null);
                    } else {
                        $reference = is_string($payload['reference'] ?? null) ? trim($payload['reference']) : '';
                        $amount = isset($payload['amount']) && is_numeric($payload['amount']) ? (float) $payload['amount'] : null;

                        if ($reference === '' || $reference !== $invoice->invoice_number) {
                            $outcome = $reference === '' ? 'reference_missing' : 'reference_mismatch';
                            $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, $this->toCentsOrNull($amount));
                        } elseif ($amount === null || $amount <= 0) {
                            $outcome = 'amount_missing';
                            $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, null);
                        } else {
                            try {
                                $this->refundInvoice(
                                    $invoice,
                                    $amount,
                                    $systemActor,
                                    isset($payload['reason']) ? (string) $payload['reason'] : 'Gateway refund',
                                    'event:'.$provider.':'.$eventId,
                                );
                                $outcome = 'processed';
                            } catch (ValidationException) {
                                $outcome = 'rejected_over_refund';
                                $this->recordReconciliation($provider, $eventId, $invoice, $payload, $outcome, $this->toCentsOrNull($amount));
                            }
                        }
                    }
                } else {
                    $outcome = 'ignored_unknown_type';
                }
            }

            $event->forceFill(['outcome' => $outcome, 'platform_invoice_id' => $invoice->id ?? $invoiceId])->save();

            $this->audit->record($actor, 'billing.gateway_event', 'saas_gateway_event', $event->id, 'success', null, [
                'provider' => $provider,
                'event_id' => $eventId,
                'type' => $type,
                'outcome' => $outcome,
                'environment' => 'sandbox',
            ]);

            return ['outcome' => $outcome, 'event' => $event->fresh()];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function reconcile(PlatformInvoice $invoice): array
    {
        $transactions = SaasTransaction::query()
            ->where('platform_invoice_id', $invoice->id)
            ->where('tenant_id', $invoice->tenant_id)
            ->orderBy('id')
            ->get();

        $reconciliations = SaasPaymentReconciliation::query()
            ->where('platform_invoice_id', $invoice->id)
            ->where('tenant_id', $invoice->tenant_id)
            ->orderByDesc('id')
            ->get();

        $payments = (float) $transactions->where('type', 'payment')->where('status', 'succeeded')->sum('amount');
        $refunds = (float) $transactions->where('type', 'refund')->where('status', 'succeeded')->sum('amount');
        $amount = (float) $invoice->amount;
        $refunded = (float) $invoice->refunded_amount;

        if ($invoice->status === 'pending') {
            $status = $reconciliations->where('status', SaasPaymentReconciliation::OPEN)->isNotEmpty()
                ? 'needs_reconciliation'
                : ($invoice->effectiveStatus() === 'expired' || $invoice->expires_at === null
                    ? 'not_payable'
                    : ($transactions->isEmpty() ? 'awaiting_payment' : 'pending_with_transactions'));
        } elseif ($invoice->status === 'paid') {
            $status = (round($payments, 2) === round($amount, 2) && round($refunds, 2) === round($refunded, 2))
                ? 'matched'
                : 'mismatch';
        } else {
            $status = 'not_payable';
        }

        return [
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'tenant_id' => $invoice->tenant_id,
                'status' => $invoice->effectiveStatus(),
                'amount' => (string) $invoice->amount,
                'discount_amount' => (string) $invoice->discount_amount,
                'refunded_amount' => (string) ($invoice->refunded_amount ?? '0.00'),
                'currency' => $invoice->currency ?: 'VND',
                'environment' => $invoice->environment ?: 'sandbox',
                'expires_at' => $invoice->expires_at?->toIso8601String(),
                'paid_at' => $invoice->paid_at?->toIso8601String(),
            ],
            'totals' => [
                'payments' => number_format($payments, 2, '.', ''),
                'refunds' => number_format($refunds, 2, '.', ''),
                'net' => number_format($payments - $refunds, 2, '.', ''),
            ],
            'status' => $status,
            'transactions' => $transactions->map(fn (SaasTransaction $transaction) => $this->transactionRow($transaction))->all(),
            'reconciliation_cases' => $reconciliations->map(fn (SaasPaymentReconciliation $case) => $this->reconciliationRow($case))->all(),
        ];
    }

    private function idempotentTransaction(?string $idempotencyKey): ?SaasTransaction
    {
        if ($idempotencyKey === null) {
            return null;
        }

        return SaasTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function reconciliationRows(?string $status = null, ?string $tenantId = null, ?int $invoiceId = null, ?int $reconciliationId = null): array
    {
        return SaasPaymentReconciliation::query()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($invoiceId !== null, fn ($query) => $query
                ->where('platform_invoice_id', $invoiceId)
                ->whereIn('tenant_id', PlatformInvoice::query()->whereKey($invoiceId)->select('tenant_id')))
            ->when($reconciliationId !== null, fn ($query) => $query->whereKey($reconciliationId))
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (SaasPaymentReconciliation $case) => $this->reconciliationRow($case))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function reconciliationRow(SaasPaymentReconciliation $case): array
    {
        return [
            'id' => $case->id,
            'platform_invoice_id' => $case->platform_invoice_id,
            'tenant_id' => $case->tenant_id,
            'provider' => $case->provider,
            'event_id' => $case->event_id,
            'invoice_reference' => $case->invoice_reference,
            'issue' => $case->issue,
            'expected_amount' => $case->expected_amount === null ? null : (string) $case->expected_amount,
            'received_amount' => $case->received_amount === null ? null : (string) $case->received_amount,
            'status' => $case->status,
            'resolved_at' => $case->resolved_at?->toIso8601String(),
            'created_at' => $case->created_at?->toIso8601String(),
        ];
    }

    public function transactionRow(SaasTransaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'tenant_id' => $transaction->tenant_id,
            'platform_invoice_id' => $transaction->platform_invoice_id,
            'subscription_id' => $transaction->subscription_id,
            'type' => $transaction->type,
            'gateway' => $transaction->gateway,
            'status' => $transaction->status,
            'amount' => (string) $transaction->amount,
            'currency' => $transaction->currency,
            'external_id' => $transaction->external_id,
            'environment' => $transaction->environment,
            'created_at' => $transaction->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{ok: bool, issue: ?string, received_cents: ?int, expected_cents: int}
     */
    private function verifyIncomingPayment(PlatformInvoice $invoice, array $payload): array
    {
        $invoiceCurrency = strtoupper((string) ($invoice->currency ?: 'VND'));
        $isWholeVnd = $invoiceCurrency === 'VND';
        $expectedWhole = $isWholeVnd ? $this->toWholeVnd((string) $invoice->amount) : null;
        $expectedCents = $isWholeVnd
            ? ($expectedWhole === null ? 0 : $expectedWhole * 100)
            : $this->toCents((string) $invoice->amount);
        $hasAmount = array_key_exists('amount', $payload)
            && $payload['amount'] !== null
            && $payload['amount'] !== '';

        if (! $hasAmount) {
            $receivedCents = null;
        } elseif ($isWholeVnd) {
            $receivedWhole = $this->toWholeVnd($payload['amount']);
            $receivedCents = $receivedWhole === null ? null : $receivedWhole * 100;
        } else {
            $receivedCents = is_numeric($payload['amount'])
                ? $this->toCents((string) $payload['amount'])
                : null;
        }

        if ((string) config('services.sepay_saas.environment', 'sandbox') !== 'sandbox') {
            return ['ok' => false, 'issue' => 'environment_unconfigured', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if (($payload['environment'] ?? null) !== 'sandbox') {
            return ['ok' => false, 'issue' => 'environment_invalid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($invoice->status !== 'pending') {
            return ['ok' => false, 'issue' => 'state_invalid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($invoice->expires_at === null) {
            return ['ok' => false, 'issue' => 'expiry_missing', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($invoice->expires_at->lessThanOrEqualTo(now())) {
            return ['ok' => false, 'issue' => 'expired', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        $reference = is_string($payload['reference'] ?? null) ? trim($payload['reference']) : '';

        if ($reference === '') {
            return ['ok' => false, 'issue' => 'reference_missing', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($reference !== (string) $invoice->invoice_number) {
            return ['ok' => false, 'issue' => 'reference_mismatch', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        $currency = is_string($payload['currency'] ?? null) ? strtoupper(trim($payload['currency'])) : null;

        if ($currency !== null && $currency !== '' && $currency !== strtoupper((string) ($invoice->currency ?: 'VND'))) {
            return ['ok' => false, 'issue' => 'currency_mismatch', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($isWholeVnd) {
            if ($expectedWhole === null) {
                return ['ok' => false, 'issue' => 'invalid_amount', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            if (! $hasAmount) {
                return ['ok' => false, 'issue' => 'amount_missing', 'received_cents' => null, 'expected_cents' => $expectedCents];
            }

            $receivedWhole = $this->toWholeVnd($payload['amount']);

            if ($receivedWhole === null) {
                return ['ok' => false, 'issue' => 'invalid_amount', 'received_cents' => null, 'expected_cents' => $expectedCents];
            }

            if ($receivedWhole < $expectedWhole) {
                return ['ok' => false, 'issue' => 'underpaid', 'received_cents' => $receivedWhole * 100, 'expected_cents' => $expectedCents];
            }

            if ($receivedWhole > $expectedWhole) {
                return ['ok' => false, 'issue' => 'overpaid', 'received_cents' => $receivedWhole * 100, 'expected_cents' => $expectedCents];
            }
        } else {
            if ($receivedCents === null) {
                return ['ok' => false, 'issue' => 'amount_missing', 'received_cents' => null, 'expected_cents' => $expectedCents];
            }

            if ($receivedCents < $expectedCents) {
                return ['ok' => false, 'issue' => 'underpaid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            if ($receivedCents > $expectedCents) {
                return ['ok' => false, 'issue' => 'overpaid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }
        }

        $tenant = Tenant::query()->find($invoice->tenant_id);

        if ($tenant === null || ! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
            return ['ok' => false, 'issue' => 'tenant_invalid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
        }

        if ($invoice->subscription_id !== null) {
            $subscription = Subscription::query()->with('plan')->whereKey($invoice->subscription_id)->first();

            if ($subscription === null || (string) $subscription->tenant_id !== (string) $invoice->tenant_id) {
                return ['ok' => false, 'issue' => 'subscription_invalid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            if ($subscription->status === 'cancelled') {
                return ['ok' => false, 'issue' => 'subscription_cancelled', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            if ($invoice->plan_id !== null && (int) $subscription->plan_id !== (int) $invoice->plan_id) {
                return ['ok' => false, 'issue' => 'plan_superseded', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            $newerSubscription = Subscription::query()
                ->where('tenant_id', $invoice->tenant_id)
                ->where('id', '>', $subscription->id)
                ->exists();

            if ($newerSubscription) {
                return ['ok' => false, 'issue' => 'plan_superseded', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }
        } elseif ($invoice->kind === 'plan_change' && $invoice->plan_id !== null) {
            $plan = Plan::query()->whereKey($invoice->plan_id)->first();

            if ($plan === null || ! $plan->is_active) {
                return ['ok' => false, 'issue' => 'plan_invalid', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            $latest = Subscription::query()
                ->where('tenant_id', $invoice->tenant_id)
                ->orderByDesc('id')
                ->first();

            if ((string) ($latest->id ?? '') !== (string) ($invoice->source_subscription_id ?? '')) {
                return ['ok' => false, 'issue' => 'plan_superseded', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }

            if ($latest !== null
                && (int) $latest->plan_id === (int) $invoice->plan_id
                && TenantPlanResolver::isEffective($latest)) {
                return ['ok' => false, 'issue' => 'plan_superseded', 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
            }
        }

        return ['ok' => true, 'issue' => null, 'received_cents' => $receivedCents, 'expected_cents' => $expectedCents];
    }

    /**
     * @return array{invoice: PlatformInvoice, transaction: SaasTransaction}
     */
    private function settleVerifiedPayment(PlatformInvoice $locked, User $actor, ?string $idempotencyKey, array $payload): array
    {
        $existing = $this->idempotentTransaction($idempotencyKey);
        if ($existing !== null) {
            return ['invoice' => $locked->fresh(), 'transaction' => $existing];
        }

        $externalId = 'SBX-'.Str::upper(Str::random(12));

        $transaction = SaasTransaction::create([
            'tenant_id' => $locked->tenant_id,
            'platform_invoice_id' => $locked->id,
            'subscription_id' => $locked->subscription_id,
            'type' => 'payment',
            'gateway' => (string) config('services.sepay_saas.gateway', 'sepay_sandbox'),
            'status' => 'succeeded',
            'amount' => $locked->amount,
            'currency' => $locked->currency ?: 'VND',
            'external_id' => $externalId,
            'idempotency_key' => $idempotencyKey,
            'payload' => $this->audit->redact($payload + ['environment' => 'sandbox']),
            'environment' => 'sandbox',
        ]);

        $locked->forceFill([
            'status' => 'paid',
            'payment_method' => 'sepay_sandbox',
            'transaction_id' => $externalId,
            'paid_at' => now(),
            'environment' => 'sandbox',
        ])->save();

        if ($locked->subscription_id !== null && $locked->renewed_at === null) {
            $subscription = Subscription::query()->whereKey($locked->subscription_id)->lockForUpdate()->first();

            if ($subscription !== null) {
                $this->subscriptions->extendPeriod($subscription);
                $locked->forceFill(['renewed_at' => now()])->save();
            }
        } elseif ($locked->subscription_id === null
            && $locked->kind === 'plan_change'
            && $locked->plan_id !== null
            && $locked->renewed_at === null) {
            $plan = Plan::query()->whereKey($locked->plan_id)->first();
            $tenant = Tenant::query()->find($locked->tenant_id);

            if ($plan !== null && $plan->is_active && $tenant !== null) {
                $start = $locked->billing_start
                    ? Carbon::parse($locked->billing_start->toDateString().' 00:00:00')
                    : now();
                $end = $locked->billing_end
                    ? Carbon::parse($locked->billing_end->toDateString().' 23:59:59')
                    : $this->subscriptions->periodEnd($start, $plan->interval);

                $newSubscription = $this->subscriptions->assign(
                    $tenant,
                    $plan,
                    'active',
                    $start,
                    $end,
                    null,
                    'invoice:'.$locked->id,
                    $actor,
                    'Kích hoạt gói '.$plan->name.' từ hoá đơn '.$locked->invoice_number,
                );

                $locked->forceFill([
                    'renewed_at' => now(),
                    'subscription_id' => $newSubscription->id,
                ])->save();
            }
        }

        $this->audit->record($actor, 'invoice.paid', 'platform_invoice', $locked->id, 'success', null, [
            'amount' => (string) $locked->amount,
            'gateway' => $transaction->gateway,
            'environment' => 'sandbox',
            'external_id' => $externalId,
        ]);

        return ['invoice' => $locked->fresh(), 'transaction' => $transaction];
    }

    private function recordReconciliation(
        string $provider,
        ?string $eventId,
        PlatformInvoice $invoice,
        array $payload,
        string $issue,
        ?int $receivedCents,
    ): void {
        SaasPaymentReconciliation::create([
            'platform_invoice_id' => $invoice->id,
            'tenant_id' => $invoice->tenant_id,
            'provider' => $provider,
            'event_id' => $eventId,
            'invoice_reference' => is_string($payload['reference'] ?? null) ? $payload['reference'] : $invoice->invoice_number,
            'issue' => $issue,
            'expected_amount' => $invoice->amount,
            'received_amount' => $receivedCents === null ? null : number_format($receivedCents / 100, 2, '.', ''),
            'payload' => $this->audit->redact($payload),
            'status' => SaasPaymentReconciliation::OPEN,
        ]);
    }

    private function issueMessage(string $issue): string
    {
        return match ($issue) {
            'underpaid' => 'Số tiền nhận thiếu so với hoá đơn; chưa ghi nhận thanh toán.',
            'overpaid' => 'Số tiền nhận vượt quá hoá đơn; chưa ghi nhận thanh toán.',
            'amount_missing' => 'Thiếu số tiền thanh toán.',
            'invalid_amount' => 'Số tiền thanh toán VND không hợp lệ.',
            'reference_missing' => 'Thiếu nội dung tham chiếu thanh toán.',
            'reference_mismatch' => 'Nội dung tham chiếu không khớp hoá đơn.',
            'currency_mismatch' => 'Loại tiền tệ không khớp hoá đơn.',
            'expired' => 'Hoá đơn đã hết hạn thanh toán.',
            'expiry_missing' => 'Hoá đơn thiếu thời hạn thanh toán.',
            'environment_invalid' => 'Giao dịch không ở môi trường sandbox hợp lệ.',
            'environment_unconfigured' => 'Chưa cấu hình môi trường sandbox cho thanh toán SaaS.',
            'subscription_cancelled' => 'Gói đăng ký đã bị hủy; không ghi nhận gia hạn.',
            'plan_superseded' => 'Gói đăng ký đã bị thay thế; không ghi nhận gia hạn.',
            'subscription_invalid' => 'Không tìm thấy gói đăng ký liên kết.',
            'tenant_invalid' => 'Cửa hàng của hoá đơn không còn hợp lệ.',
            'plan_invalid' => 'Gói dịch vụ không còn hiệu lực.',
            'state_invalid' => 'Trạng thái hoá đơn không cho phép thanh toán.',
            default => 'Thanh toán không hợp lệ.',
        };
    }

    private function environmentIssue(array $payload): ?string
    {
        if ((string) config('services.sepay_saas.environment', 'sandbox') !== 'sandbox') {
            return 'environment_unconfigured';
        }

        if (($payload['environment'] ?? null) !== 'sandbox') {
            return 'environment_invalid';
        }

        return null;
    }

    private function assertSandboxEnvironment(): void
    {
        if ((string) config('services.sepay_saas.environment', 'sandbox') !== 'sandbox') {
            throw new RuntimeException('SaaS billing chỉ cho phép môi trường sandbox.');
        }
    }

    private function toCents(string $amount): int
    {
        $normalized = preg_replace('/[^0-9.\-]/', '', $amount) ?? '0';
        $float = round((float) $normalized, 2);

        return (int) round($float * 100);
    }

    private function toWholeVnd(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= 999_999_999_999 ? $value : null;
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value < 0 || $value > 999_999_999_999 || floor($value) !== $value) {
                return null;
            }

            return (int) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if (preg_match('/\A\d{1,12}(?:\.0+)?\z/', $trimmed) !== 1) {
                return null;
            }

            $whole = (int) explode('.', $trimmed, 2)[0];

            return $whole <= 999_999_999_999 ? $whole : null;
        }

        return null;
    }

    private function toCentsOrNull(?float $amount): ?int
    {
        return $amount === null ? null : (int) round(round($amount, 2) * 100);
    }

    private function systemActor(): User
    {
        $actor = new User;
        $actor->email = 'system@sandbox.local';
        $actor->platform_role = 'super_admin';
        $actor->is_super_admin = true;

        return $actor;
    }

    private function nextInvoiceNumber(): string
    {
        do {
            $number = 'INV-'.now()->format('Ym').'-'.Str::upper(Str::random(6));
        } while (PlatformInvoice::withTrashed()->where('invoice_number', $number)->exists());

        return $number;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
