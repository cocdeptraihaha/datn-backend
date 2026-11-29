<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAccessController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $membership = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', tenant('id'))
            ->firstOrFail();

        $storeName = tenant('store_name') ?? tenant('id');
        $domain = tenant()->domains()->orderBy('id')->value('domain');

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

        return ApiResponse::item([
            'tenant' => tenant('id'),
            'name' => $storeName,
            'domain' => $domain,
            'role' => $membership->role,
            'permissions' => $membership->effectivePermissions(),
            'stores' => $stores,
        ]);
    }
}
