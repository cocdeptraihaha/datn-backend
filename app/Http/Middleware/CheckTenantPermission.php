<?php

namespace App\Http\Middleware;

use App\Models\UserTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckTenantPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if ($permissions === []) {
            return response()->json(['message' => 'Permission requirement is not configured.'], 403);
        }

        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // The tenant comes only from the tenancy middleware initialized from the request host.
        // Never trust caller-controlled headers or route parameters to choose an authorization scope.
        $tenantId = tenant('id');

        if (! $tenantId) {
            return response()->json(['message' => 'Tenant context missing.'], 400);
        }

        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant || $membership->tenant_id !== $tenantId) {
            $membership = UserTenant::query()
                ->where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->first();
        }

        if (! $membership) {
            return response()->json(['message' => 'Forbidden: You do not belong to this store.'], 403);
        }

        // Dùng chung một nguồn với access-context để biên quyền của staff
        // đã được gán tường minh áp dụng đồng nhất cho mọi API.
        $granted = $membership->effectivePermissions();
        $allowed = in_array('*', $granted, true)
            || array_diff($permissions, $granted) === [];

        if (! $allowed) {
            return response()->json([
                'message' => 'Forbidden: Insufficient permissions.',
                'required_permissions' => $permissions,
            ], 403);
        }

        return $next($request);
    }
}
