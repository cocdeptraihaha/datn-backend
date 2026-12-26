<?php

namespace App\Services\Payment;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentNotification;
use App\Models\PaymentReconciliation;
use App\Models\Tenant;
use App\Services\Orders\PaymentNoticeService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Support\Facades\DB;

class BankHubIpnSettlementService
{
    public function __construct(
        private readonly PaymentNoticeService $notices,
    ) {}

    /**
     * Settle one authenticated Bank Hub IPN payload.
     *
     * The notification row is written first with createOrFirst keyed on
     * provider + transaction_id, so a repeated IPN reuses the original row and
     * can never create a second payment. Shop context comes from the transfer
     * code found in the content/payment_code, not from the sender.
     */
    public function settle(array $transaction): void
    {
        $whole = $this->wholeVnd($transaction['amount']);
        $lastFour = $this->lastFour((string) $transaction['account_number']);
        $transferCode = null;
        $connection = null;
        $tenant = null;

        if ($transaction['transfer_type'] === 'credit') {
            $count = preg_match_all(
                '/(?<![A-Z0-9])BH([1-9][0-9]{0,17})X[A-F0-9]{16}(?![A-Z0-9])/',
                strtoupper(($transaction['payment_code'] ?? '').' '.($transaction['content'] ?? '')),
                $matches,
            );
            $codes = $count === false ? [] : array_values(array_unique($matches[0]));

            if (count($codes) === 1) {
                $transferCode = $codes[0];
                $connection = BankHubConnection::query()->find($matches[1][0]);
                if ($connection !== null) {
                    $tenant = Tenant::query()->find($connection->tenant_id);
                }
            }
        }

        $notification = PaymentNotification::query()->createOrFirst(
            [
                'provider' => 'sepay_bank_hub',
                'transaction_id' => (string) $transaction['transaction_id'],
            ],
            [
                'transfer_type' => $transaction['transfer_type'],
                'issue' => $transaction['transfer_type'] === 'debit' ? 'debit_not_supported' : 'received',
                'tenant_id' => $transaction['transfer_type'] === 'credit' ? $tenant?->id : null,
                'received_dong' => $whole,
                'received_account_last4' => $lastFour,
                'transfer_code' => $transferCode,
                'payload' => ['amount_valid' => $whole !== null],
                'status' => PaymentNotification::OPEN,
            ],
        );

        if (! $notification->wasRecentlyCreated) {
            $existingTenantId = (string) ($notification->tenant_id ?? '');

            if ($tenant !== null
                && $existingTenantId !== ''
                && $existingTenantId !== (string) $tenant->id) {
                $this->handleExistingNotification($notification, $transaction, $tenant, $transferCode, $whole, $lastFour);
            } elseif ($notification->issue === 'received') {
                $this->processNotification($notification, $transaction, $tenant, $transferCode, $whole, $lastFour);
            } else {
                $this->handleExistingNotification($notification, $transaction, $tenant, $transferCode, $whole, $lastFour);
            }

            return;
        }

        if ($transaction['transfer_type'] === 'debit') {
            return;
        }

        $this->processNotification($notification, $transaction, $tenant, $transferCode, $whole, $lastFour);
    }

    private function processNotification(
        PaymentNotification $notification,
        array $transaction,
        ?Tenant $tenant,
        ?string $transferCode,
        ?int $whole,
        ?string $lastFour,
    ): void {
        if ($transaction['transfer_type'] === 'debit') {
            return;
        }

        if ($tenant === null || $transferCode === null) {
            $this->finalizeNotification($notification, $whole === null ? 'invalid_amount' : 'unmatched_reference', null, null, null, $whole, false, $transferCode, $lastFour);

            return;
        }

        // Payment, order and reconciliation rows belong to the tenant schema;
        // the row locks below serialize concurrent IPNs for the same payment.
        $result = $tenant->run(function () use ($transaction, $transferCode, $whole) {
            return DB::transaction(function () use ($transaction, $transferCode, $whole) {
                $payment = BankHubPayment::query()->where('transfer_code', $transferCode)->lockForUpdate()->first();

                if ($payment === null) {
                    $this->recordReconciliation(null, 'unmatched_reference', null, $transferCode, null, $whole, $transaction, false);

                    return ['outcome' => 'unmatched_reference', 'order' => null, 'payment' => null, 'account_matches' => false];
                }

                $order = Order::query()->lockForUpdate()->find($payment->order_id);
                $accountMatches = $payment->account_xid === strtolower((string) $transaction['bank_account_xid'])
                    && $payment->account_number === $transaction['account_number'];

                if ($whole === null) {
                    $this->recordReconciliation($order, 'invalid_amount', $payment, $transferCode, $payment->amount_vnd, null, $transaction, $accountMatches);

                    return ['outcome' => 'invalid_amount', 'order' => $order, 'payment' => $payment, 'account_matches' => $accountMatches];
                }

                if ($payment->transaction_id !== null) {
                    $issue = $payment->transaction_id === (string) $transaction['transaction_id'] ? 'duplicate' : 'second_deposit';
                    $this->recordReconciliation($order, $issue, $payment, $transferCode, $payment->amount_vnd, $whole, $transaction, $accountMatches);

                    return ['outcome' => $issue, 'order' => $order, 'payment' => $payment, 'account_matches' => $accountMatches];
                }

                if (! $accountMatches) {
                    $this->recordReconciliation($order, 'unmatched_reference', $payment, $transferCode, $payment->amount_vnd, $whole, $transaction, false);

                    return ['outcome' => 'unmatched_reference', 'order' => $order, 'payment' => $payment, 'account_matches' => false];
                }

                if ($payment->isExpired()) {
                    $this->recordReconciliation($order, 'late', $payment, $transferCode, $payment->amount_vnd, $whole, $transaction, true);

                    return ['outcome' => 'late', 'order' => $order, 'payment' => $payment, 'account_matches' => true];
                }

                if ($whole !== $payment->amount_vnd) {
                    $issue = $whole < $payment->amount_vnd ? 'underpaid' : 'overpaid';
                    $this->recordReconciliation($order, $issue, $payment, $transferCode, $payment->amount_vnd, $whole, $transaction, true);

                    return ['outcome' => $issue, 'order' => $order, 'payment' => $payment, 'account_matches' => true];
                }

                if ($order === null
                    || $order->payment_method !== 'banking'
                    || $order->status === 'cancelled'
                    || $order->financial_status !== 'pending') {
                    $this->recordReconciliation($order, 'order_not_pending', $payment, $transferCode, $payment->amount_vnd, $whole, $transaction, true);

                    return ['outcome' => 'order_not_pending', 'order' => $order, 'payment' => $payment, 'account_matches' => true];
                }

                $payment->update(['transaction_id' => (string) $transaction['transaction_id'], 'paid_at' => now()]);
                $order->update(['financial_status' => 'paid']);

                PaymentEvent::create([
                    'order_id' => $order->id,
                    'event_type' => PaymentEvent::BANK_IPN_MATCHED,
                    'actor_type' => 'system',
                    'actor_id' => null,
                    'amount_dong' => $whole,
                    'is_sandbox' => true,
                    'evidence_type' => 'bank_ipn',
                    'evidence_reference' => (string) $transaction['transaction_id'],
                    'meta' => [
                        'transfer_code' => $payment->transfer_code,
                        'payment_content' => $this->paymentContent($transaction),
                    ],
                    'occurred_at' => now(),
                ]);

                $this->notices->notify($order, 'paid', (string) $transaction['transaction_id']);

                DashboardCache::forgetAfterCommit();

                return ['outcome' => 'processed', 'order' => $order, 'payment' => $payment, 'account_matches' => true];
            });
        });

        $payment = $result['payment'] ?? null;
        $order = $result['order'] ?? null;

        $this->finalizeNotification(
            $notification,
            (string) $result['outcome'],
            (string) $tenant->id,
            $order?->id,
            $payment?->amount_vnd,
            $whole,
            (bool) ($result['account_matches'] ?? false),
            $transferCode,
            $lastFour,
        );
    }

    private function handleExistingNotification(
        PaymentNotification $notification,
        array $transaction,
        ?Tenant $tenant,
        ?string $transferCode,
        ?int $whole,
        ?string $lastFour,
    ): void {
        if ($transaction['transfer_type'] === 'debit' || $notification->transfer_type === 'debit') {
            return;
        }

        $existingTenantId = (string) ($notification->tenant_id ?? '');

        if ($tenant !== null && $transferCode !== null
            && $existingTenantId !== ''
            && $existingTenantId !== (string) $tenant->id) {
            // A replay from a different shop must only record reconciliation in
            // that shop's schema; it can never settle the original payment.
            $tenant->run(function () use ($transaction, $transferCode, $whole) {
                DB::transaction(function () use ($transaction, $transferCode, $whole) {
                    $payment = BankHubPayment::query()->where('transfer_code', $transferCode)->lockForUpdate()->first();
                    $order = $payment ? Order::query()->lockForUpdate()->find($payment->order_id) : null;

                    $this->recordReconciliation(
                        $order,
                        'duplicate',
                        $payment,
                        $transferCode,
                        $payment?->amount_vnd,
                        $whole,
                        $transaction,
                        $payment?->account_xid === strtolower((string) $transaction['bank_account_xid'])
                            && $payment->account_number === $transaction['account_number'],
                    );
                });
            });

            return;
        }

        if ($notification->issue === 'received'
            || in_array($notification->issue, [
                'unmatched_reference', 'invalid_amount', 'underpaid', 'overpaid', 'order_not_pending', 'late',
            ], true)) {
            if ($tenant === null || $transferCode === null) {
                $this->finalizeNotification($notification, $whole === null ? 'invalid_amount' : 'unmatched_reference', null, null, null, $whole, false, $transferCode, $lastFour);

                return;
            }

            $this->processNotification($notification, $transaction, $tenant, $transferCode, $whole, $lastFour);

            return;
        }

        if ($tenant === null || $transferCode === null) {
            return;
        }

        if (in_array($notification->issue, ['processed', 'duplicate', 'second_deposit'], true)) {
            $tenant->run(function () use ($transaction, $transferCode, $whole) {
                DB::transaction(function () use ($transaction, $transferCode, $whole) {
                    $payment = BankHubPayment::query()->where('transfer_code', $transferCode)->lockForUpdate()->first();
                    if ($payment === null) {
                        return;
                    }

                    $order = Order::query()->lockForUpdate()->find($payment->order_id);
                    $this->recordReconciliation(
                        $order,
                        'duplicate',
                        $payment,
                        $transferCode,
                        $payment->amount_vnd,
                        $whole,
                        $transaction,
                        $payment->account_xid === strtolower((string) $transaction['bank_account_xid'])
                            && $payment->account_number === $transaction['account_number'],
                    );
                });
            });
        }
    }

    private function finalizeNotification(
        PaymentNotification $notification,
        string $outcome,
        ?string $tenantId,
        ?int $orderId,
        ?int $expected,
        ?int $received,
        bool $accountMatches,
        ?string $transferCode,
        ?string $lastFour,
    ): void {
        $current = $notification->fresh();
        if ($current === null || ! in_array($current->issue, [
            'received', 'unmatched_reference', 'invalid_amount', 'underpaid', 'overpaid', 'order_not_pending', 'late',
        ], true)) {
            return;
        }

        $current->update([
            'issue' => $outcome,
            'tenant_id' => $tenantId ?? $current->tenant_id,
            'order_id' => $orderId,
            'expected_dong' => $expected,
            'received_dong' => $received,
            'account_matches_shop' => $accountMatches,
            'transfer_code' => $transferCode,
            'received_account_last4' => $lastFour,
            'payload' => ['amount_valid' => $received !== null],
        ]);
    }

    private function recordReconciliation(
        ?Order $order,
        string $issue,
        ?BankHubPayment $payment,
        ?string $transferCode,
        ?int $expected,
        ?int $received,
        array $transaction,
        bool $accountMatches,
    ): void {
        $exists = PaymentReconciliation::query()
            ->where('source', 'bank_hub_ipn')
            ->where('issue', $issue)
            ->where('transaction_id', (string) $transaction['transaction_id'])
            ->exists();

        if ($exists) {
            return;
        }

        PaymentReconciliation::create([
            'order_id' => $order?->id,
            'source' => 'bank_hub_ipn',
            'issue' => $issue,
            'transaction_id' => (string) $transaction['transaction_id'],
            'transfer_code' => $transferCode,
            'expected_dong' => $expected,
            'received_dong' => $received,
            'payload' => [
                'received_account_last4' => $this->lastFour((string) $transaction['account_number']),
                'account_matches_shop' => $accountMatches,
            ],
            'status' => PaymentReconciliation::OPEN,
        ]);

        DashboardCache::forgetAfterCommit();
    }

    /**
     * Persist only the actual confirmed credit's memo, never the full IPN
     * payload or the expected payment code. A malformed memo cannot prevent
     * an otherwise valid settlement. Redact known receiving account identifiers
     * and explicitly marked credentials; keep the remaining text plain.
     */
    private function paymentContent(array $transaction): ?string
    {
        $value = $transaction['content'] ?? null;
        if (! is_string($value) || mb_strlen($value) > 4096) {
            return null;
        }

        $memo = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value);
        if ($memo === null) {
            return null;
        }

        foreach (['account_number', 'bank_account_xid'] as $field) {
            $identifier = $transaction[$field] ?? null;
            if (is_string($identifier) && trim($identifier) !== '') {
                $memo = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($identifier, '/').'(?![\p{L}\p{N}])/iu', '[đã ẩn]', $memo);
                if ($memo === null) {
                    return null;
                }
            }
        }
        $memo = preg_replace('/\b(?:Authorization\s*:\s*)?(?:Bearer|Apikey)\s+[A-Za-z0-9._~+\/=\-]{8,}/iu', '[đã ẩn]', $memo);
        if ($memo === null) {
            return null;
        }
        $memo = preg_replace('/\b(?:api[-_]?key|password|secret|(?:access[-_])?token|authorization)\s*[:=]\s*\S+/iu', '[đã ẩn]', $memo);
        if ($memo === null) {
            return null;
        }

        $memo = trim($memo);

        return $memo === '' || mb_strlen($memo) > 4096 ? null : $memo;
    }

    private function wholeVnd(mixed $value): ?int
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

        if (is_string($value) && preg_match('/\A\d{1,12}(?:\.0+)?\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function lastFour(string $accountNumber): ?string
    {
        return strlen($accountNumber) > 4 ? substr($accountNumber, -4) : null;
    }
}
