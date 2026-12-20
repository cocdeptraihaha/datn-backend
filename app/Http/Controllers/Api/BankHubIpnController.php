<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\BankHubIpnSettlementService;
use App\Services\Payment\BankHubService;
use App\Services\Platform\SaasBankHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankHubIpnController extends Controller
{
    public function __construct(
        private readonly BankHubService $bankHub,
        private readonly BankHubIpnSettlementService $settlements,
        private readonly SaasBankHubService $saasSettlements,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($this->bankHub->enabled() || $this->bankHub->saasIpnEnabled(), 404);
        abort_unless(hash_equals('Apikey '.config('services.sepay_bank_hub.ipn_key'), (string) $request->header('Authorization')), 401);

        $transaction = $request->validate([
            'transfer_type' => ['required', 'string', 'in:credit,debit'],
            'transaction_id' => ['required', 'string', 'max:100'],
            'bank_account_xid' => ['required', 'uuid'],
            'account_number' => ['required', 'string', 'max:34'],
            'amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:10'],
            'content' => ['nullable', 'string', 'max:4096'],
            'payment_code' => ['nullable', 'string', 'max:100'],
        ]);

        $platformXid = $this->bankHub->saasAccountXid();
        $platformAccount = $this->bankHub->saasAccountNumber();
        $incomingXid = strtolower((string) $transaction['bank_account_xid']);
        $incomingAccount = (string) $transaction['account_number'];
        $references = $this->saasSettlements->classifyIpn($transaction);

        if ($references['has_bh_reference'] && $references['has_invoice_reference']) {
            return response()->json(['success' => true]);
        }

        if ($references['has_bh_reference']) {
            abort_unless($this->bankHub->enabled(), 404);
            $this->settlements->settle($transaction);

            return response()->json(['success' => true]);
        }

        if ($references['has_invoice_reference']) {
            $platformXidMatches = $platformXid !== null && hash_equals($platformXid, $incomingXid);
            $platformAccountMatches = $platformAccount !== null && hash_equals($platformAccount, $incomingAccount);

            if ($platformXidMatches
                && $platformAccountMatches
                && ! $references['invoice_ambiguous']
                && $references['invoice_reference'] !== null) {
                abort_unless($this->bankHub->saasIpnEnabled(), 404);
                $this->saasSettlements->settleIpn($transaction, $references['invoice_reference']);
            }

            return response()->json(['success' => true]);
        }

        if ($platformXid !== null && hash_equals($platformXid, $incomingXid)) {
            if ($this->bankHub->enabled()) {
                $this->settlements->settle($transaction);
            }

            return response()->json(['success' => true]);
        }

        abort_unless($this->bankHub->enabled(), 404);
        $this->settlements->settle($transaction);

        return response()->json(['success' => true]);
    }
}
