<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Payment\BankHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankHubConnectionController extends Controller
{
    public function show(BankHubService $bankHub): JsonResponse
    {
        $enabled = $bankHub->enabled();
        $connection = $enabled ? $bankHub->connection() : null;

        $activeAccountKeys = null;
        if ($connection?->company_xid) {
            $status = $bankHub->syncAccountStatus($connection);
            $connection = $status['connection'];
            $activeAccountKeys = $status['active_account_keys'];
        }

        return ApiResponse::item([
            'enabled' => $enabled,
            'active_account_keys' => $activeAccountKeys,
            'account' => $connection?->account_xid ? [
                'account_key' => $bankHub->accountKey($connection, $connection->account_xid),
                'bank_name' => $connection->bank_name,
                'account_holder' => $connection->account_holder,
                'last_four' => substr($connection->account_number, -4),
                'qr_status' => $connection->qr_status,
            ] : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function link(BankHubService $bankHub): JsonResponse
    {
        abort_unless($bankHub->enabled(), 503, 'SePay Bank Hub sandbox chưa được cấu hình.');

        return ApiResponse::item(['hosted_link_url' => $bankHub->startLink()])
            ->header('Cache-Control', 'no-store');
    }

    public function unlink(Request $request, BankHubService $bankHub): JsonResponse
    {
        abort_unless($bankHub->enabled(), 503, 'SePay Bank Hub sandbox chưa được cấu hình.');

        // The owner must provide an opaque precondition to prevent unlinking a
        // different account than the confirmed one; it never selects the target.
        $validated = $request->validate([
            'expected_account_key' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'tenant_id' => ['prohibited'],
            'company_xid' => ['prohibited'],
            'bank_account_xid' => ['prohibited'],
            'account_xid' => ['prohibited'],
            'account_number' => ['prohibited'],
            'purpose' => ['prohibited'],
            'completion_redirect_uri' => ['prohibited'],
        ]);

        return ApiResponse::item($bankHub->startUnlink($validated['expected_account_key']))
            ->header('Cache-Control', 'no-store');
    }
}
