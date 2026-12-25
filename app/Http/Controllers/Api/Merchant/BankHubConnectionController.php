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

        if ($connection?->company_xid) {
            $connection = $bankHub->syncAccount($connection);
        }

        return ApiResponse::item([
            'enabled' => $enabled,
            'account' => $connection?->account_xid ? [
                'bank_name' => $connection->bank_name,
                'account_holder' => $connection->account_holder,
                'last_four' => substr($connection->account_number, -4),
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

        // The owner may request a hosted flow, but cannot supply its target or purpose.
        $request->validate([
            'tenant_id' => ['prohibited'],
            'company_xid' => ['prohibited'],
            'bank_account_xid' => ['prohibited'],
            'account_xid' => ['prohibited'],
            'account_number' => ['prohibited'],
            'purpose' => ['prohibited'],
            'completion_redirect_uri' => ['prohibited'],
        ]);

        return ApiResponse::item(['hosted_link_url' => $bankHub->startUnlink()])
            ->header('Cache-Control', 'no-store');
    }
}
