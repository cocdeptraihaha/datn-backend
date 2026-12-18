<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PaymentNotification;
use App\Models\User;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnmatchedPaymentController extends Controller
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->permissions->isSuperAdmin($user), 403);

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in([
                PaymentNotification::OPEN,
                PaymentNotification::RESOLVED,
                PaymentNotification::DISMISSED,
            ])],
            'issue' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PaymentNotification::query()->unassigned();

        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        } else {
            $query->where('status', PaymentNotification::OPEN);
        }

        if (($validated['issue'] ?? null) !== null) {
            $query->where('issue', $validated['issue']);
        }

        $rows = $query->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->through(fn (PaymentNotification $notification): array => [
                'id' => $notification->id,
                'source' => $notification->provider,
                'transaction_id' => $notification->transaction_id,
                'transfer_type' => $notification->transfer_type,
                'issue' => $notification->issue,
                'transfer_code' => $notification->transfer_code,
                'expected_dong' => $notification->expected_dong,
                'received_dong' => $notification->received_dong,
                'account_matches_shop' => $notification->account_matches_shop,
                'received_account_last4' => $notification->received_account_last4,
                'status' => $notification->status,
                'created_at' => $notification->created_at?->toIso8601String(),
            ]);

        return ApiResponse::paginated($rows);
    }
}
