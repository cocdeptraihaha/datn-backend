<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\BankHubIpnSettlementService;
use App\Services\Payment\BankHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankHubIpnController extends Controller
{
    public function __construct(
        private readonly BankHubService $bankHub,
        private readonly BankHubIpnSettlementService $settlements,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($this->bankHub->enabled(), 404);
        abort_unless(hash_equals('Apikey '.config('services.sepay_bank_hub.ipn_key'), (string) $request->header('Authorization')), 401);

        $transaction = $request->validate([
            'transfer_type' => ['required', 'string', 'in:credit,debit'],
            'transaction_id' => ['required', 'string', 'max:100'],
            'bank_account_xid' => ['required', 'uuid'],
            'account_number' => ['required', 'string', 'max:34'],
            'amount' => ['required', 'numeric', 'min:0'],
            'content' => ['nullable', 'string', 'max:4096'],
            'payment_code' => ['nullable', 'string', 'max:100'],
        ]);

        $this->settlements->settle($transaction);

        return response()->json(['success' => true]);
    }
}
