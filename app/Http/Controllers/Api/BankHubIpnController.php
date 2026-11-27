<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\BankHubService;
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
                    if ($payment === null || $payment->transaction_id !== null
                        || $payment->account_xid !== strtolower($transaction['bank_account_xid'])
                        || $payment->account_number !== $transaction['account_number']
                        || ! preg_match('/\A[0-9]{1,12}(?:\.0+)?\z/', (string) $transaction['amount'])
                        || $payment->amount_vnd !== (int) $transaction['amount']) {
                        return;
                    }

                    $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
                    if ($order->payment_method !== 'banking' || $order->status === 'cancelled' || $order->financial_status !== 'pending') {
                        return;
                    }

                    $payment->update(['transaction_id' => $transaction['transaction_id'], 'paid_at' => now()]);
                    $order->update(['financial_status' => 'paid']);
                });
            } catch (UniqueConstraintViolationException) {
                // A concurrent delivery already recorded this transaction ID.
            }
        });
    }
}
