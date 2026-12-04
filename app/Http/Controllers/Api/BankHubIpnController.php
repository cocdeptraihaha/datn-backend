<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Models\Tenant;
use App\Services\BankHubService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankHubIpnController extends Controller
{
    public function __invoke(Request $request, BankHubService $bankHub): JsonResponse
    {
        abort_unless($bankHub->enabled(), 404);
        abort_unless(hash_equals('Apikey '.config('services.sepay_bank_hub.ipn_key'), (string) $request->header('Authorization')), 401);

        $transaction = $request->validate([
            'transfer_type' => ['required', 'in:credit,debit'],
            'transaction_id' => ['required', 'string', 'max:100'],
            'bank_account_xid' => ['required', 'uuid'],
            'account_number' => ['required', 'string', 'max:34'],
            'amount' => ['required', 'numeric', 'min:0'],
            'content' => ['nullable', 'string', 'max:4096'],
            'payment_code' => ['nullable', 'string', 'max:100'],
        ]);

        if ($transaction['transfer_type'] === 'credit') {
            $this->confirmPayment($transaction);
        }

        return response()->json(['success' => true]);
    }

    private function confirmPayment(array $transaction): void
    {
        preg_match_all('/(?<![A-Z0-9])BH([1-9][0-9]{0,17})X[A-F0-9]{16}(?![A-Z0-9])/',
            strtoupper(($transaction['payment_code'] ?? '').' '.($transaction['content'] ?? '')), $matches);
        if (count(array_unique($matches[0])) !== 1) {
            return;
        }

        $connection = BankHubConnection::query()->find($matches[1][0]);
        $tenant = $connection ? Tenant::query()->find($connection->tenant_id) : null;
        if ($tenant === null) {
            return;
        }

        $tenant->run(function () use ($matches, $transaction): void {
            try {
                DB::transaction(function () use ($matches, $transaction): void {
                    $payment = BankHubPayment::query()->where('transfer_code', $matches[0][0])->lockForUpdate()->first();

                    if ($payment === null) {
                        return;
                    }

                    $order = Order::query()->lockForUpdate()->find($payment->order_id);
                    $received = (int) $transaction['amount'];
                    $accountMatches = $payment->account_xid === strtolower($transaction['bank_account_xid'])
                        && $payment->account_number === $transaction['account_number'];

                    // Duplicate delivery of an already-applied transaction.
                    if ($payment->transaction_id !== null) {
                        $this->recordReconciliation(
                            $order,
                            $payment->transaction_id === $transaction['transaction_id'] ? 'duplicate' : 'unmatched_reference',
                            $payment,
                            $received,
                            $transaction,
                        );

                        return;
                    }

                    if (! $accountMatches) {
                        $this->recordReconciliation($order, 'unmatched_reference', $payment, $received, $transaction);

                        return;
                    }

                    if (! preg_match('/\A[0-9]{1,12}(?:\.0+)?\z/', (string) $transaction['amount'])) {
                        $this->recordReconciliation($order, 'unmatched_reference', $payment, $received, $transaction);

                        return;
                    }

                    if ($received !== $payment->amount_vnd) {
                        // Under/over payment never marks paid; it is queued for a human.
                        $this->recordReconciliation(
                            $order,
                            $received < $payment->amount_vnd ? 'underpaid' : 'overpaid',
                            $payment,
                            $received,
                            $transaction,
                        );

                        return;
                    }

                    if ($order === null
                        || $order->payment_method !== 'banking'
                        || $order->status === 'cancelled'
                        || $order->financial_status !== 'pending') {
                        // Late payment against a no-longer-pending order.
                        $this->recordReconciliation($order, 'order_not_pending', $payment, $received, $transaction);

                        return;
                    }

                    $payment->update(['transaction_id' => $transaction['transaction_id'], 'paid_at' => now()]);
                    $order->update(['financial_status' => 'paid']);

                    PaymentEvent::create([
                        'order_id' => $order->id,
                        'event_type' => PaymentEvent::BANK_IPN_MATCHED,
                        'actor_type' => 'system',
                        'actor_id' => null,
                        'amount_dong' => $received,
                        // This integration talks to the Bank Hub *sandbox*, so the
                        // money is simulated and must never count as real receipt.
                        'is_sandbox' => true,
                        'evidence_type' => 'bank_ipn',
                        'evidence_reference' => (string) $transaction['transaction_id'],
                        'meta' => ['transfer_code' => $payment->transfer_code],
                        'occurred_at' => now(),
                    ]);

                    DashboardCache::forgetAfterCommit();
                });
            } catch (UniqueConstraintViolationException) {
                // A concurrent delivery already recorded this transaction ID.
            }
        });
    }

    /**
     * Queue an auditable exception without changing the order.
     *
     * Evidence is sanitized: the callback may reference an account that is not
     * the target shop's, so the other account number and the raw transfer
     * content are never stored (a merchant list must not expose them). Only a
     * masked hint and the amount/issue are kept.
     */
    private function recordReconciliation(
        ?Order $order,
        string $issue,
        BankHubPayment $payment,
        int $received,
        array $transaction,
    ): void {
        $exists = PaymentReconciliation::query()
            ->where('source', 'bank_hub_ipn')
            ->where('issue', $issue)
            ->where('transaction_id', (string) $transaction['transaction_id'])
            ->exists();

        if ($exists) {
            return;
        }

        $receivedAccount = (string) $transaction['account_number'];
        $lastFour = strlen($receivedAccount) > 4 ? substr($receivedAccount, -4) : null;

        PaymentReconciliation::create([
            'order_id' => $order?->id,
            'source' => 'bank_hub_ipn',
            'issue' => $issue,
            'transaction_id' => (string) $transaction['transaction_id'],
            'transfer_code' => $payment->transfer_code,
            'expected_dong' => $payment->amount_vnd,
            'received_dong' => $received,
            'payload' => [
                // Masked only; never the full foreign account or raw content.
                'received_account_last4' => $lastFour,
                'account_matches_shop' => $payment->account_number === $receivedAccount,
            ],
            'status' => PaymentReconciliation::OPEN,
        ]);

        DashboardCache::forgetAfterCommit();
    }
}
