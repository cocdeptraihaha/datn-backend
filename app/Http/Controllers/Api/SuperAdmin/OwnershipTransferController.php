<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Platform\OwnershipTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnershipTransferController extends Controller
{
    public function __construct(private readonly OwnershipTransferService $transfers) {}

    public function preview(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate(['target_user_id' => 'required|integer|exists:users,id']);
        $tenant = Tenant::assigned()->findOrFail($id);

        return ApiResponse::item($this->transfers->preview($tenant, (int) $validated['target_user_id']));
    }

    public function execute(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'target_user_id' => 'required|integer|exists:users,id',
            'target_email' => 'required|email',
            'expected_owner_id' => 'required|integer|min:1',
            'expected_ownership_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'confirm' => 'required|boolean',
            'reason' => 'required|string|max:1000',
        ]);

        $tenant = Tenant::assigned()->findOrFail($id);

        $result = $this->transfers->execute(
            $tenant,
            (int) $validated['target_user_id'],
            $validated['target_email'],
            (bool) $validated['confirm'],
            $validated['reason'],
            (int) $validated['expected_owner_id'],
            $validated['expected_ownership_revision'],
            $request->user(),
        );

        return ApiResponse::entity([
            'transfer' => $result['transfer'],
            'tenant' => TenantResource::make($result['tenant']->load(['domains', 'users', 'activeSubscription.plan'])),
        ], 'Tenant ownership transferred.');
    }
}
