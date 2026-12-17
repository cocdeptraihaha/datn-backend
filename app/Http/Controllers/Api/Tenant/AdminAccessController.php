<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Models\UserTenant;
use App\Services\Platform\PlatformSettingsService;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAccessController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $supportSession = $request->attributes->get('support_access_session');

        if ($supportSession !== null) {
            $tenant = tenant();
            $domain = $tenant->domains()->orderBy('id')->value('domain');

            return ApiResponse::item([
                'tenant' => tenant('id'),
                'name' => tenant('store_name') ?? tenant('id'),
                'domain' => $domain,
                'role' => 'owner',
                'permissions' => ['*'],
                'stores' => [[
                    'id' => tenant('id'),
                    'name' => tenant('store_name') ?? tenant('id'),
                    'domain' => $domain,
                    'role' => 'owner',
                    'groups' => null,
                ]],
                'support_access' => [
                    'session_id' => $supportSession->id,
                    'reason' => $supportSession->reason,
                    'read_only' => (bool) $supportSession->read_only,
                    'expires_at' => $supportSession->expires_at?->toIso8601String(),
                ],
            ]);
        }

        $membership = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', tenant('id'))
            ->firstOrFail();

        $storeName = tenant('store_name') ?? tenant('id');
        $domain = tenant()->domains()->orderBy('id')->value('domain');
        $tenantRecord = Tenant::query()->find(tenant('id'));

        $stores = UserTenant::query()
            ->with(['tenant.domains'])
            ->where('user_id', $request->user()->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (UserTenant $membership) {
                $tenant = $membership->tenant;

                if (! $tenant) {
                    return null;
                }

                return [
                    'id' => $tenant->id,
                    'name' => $tenant->store_name ?? $tenant->id,
                    'domain' => $tenant->domains->sortBy('id')->first()?->domain,
                    'role' => $membership->role,
                    // Permission groups of this membership only. NULL keeps the
                    // legacy role-based allowlist; [] means an explicit empty grant.
                    'groups' => StaffPermissionCatalog::groupsForPermissions($membership->permissions),
                ];
            })
            ->filter()
            ->values();

        $payload = [
            'tenant' => tenant('id'),
            'name' => $storeName,
            'domain' => $domain,
            'role' => $membership->role,
            'permissions' => $membership->effectivePermissions(),
            'stores' => $stores,
        ];

        // Chỉ bổ sung khi shop bị tạm dừng để giữ nguyên shape cũ cho shop bình thường.
        if ($tenantRecord !== null && $tenantRecord->status === 'suspended') {
            $settings = app(PlatformSettingsService::class);
            $payload['tenant_status'] = 'suspended';
            $payload['suspended_at'] = $tenantRecord->suspended_at?->toIso8601String();
            $payload['suspension_reason'] = $tenantRecord->suspension_reason;
            $payload['support_email'] = $settings->supportEmail();
            $payload['can_write'] = false;
        }

        return ApiResponse::item($payload);
    }
}
