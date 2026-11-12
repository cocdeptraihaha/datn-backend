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

        $tenantId = tenant('id') ?? $request->header('X-Tenant') ?? $request->route('tenant');

        if (! $tenantId) {
            return response()->json(['message' => 'Tenant context missing.'], 400);
        }

        $membership = UserTenant::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->first();

        if (! $membership) {
            return response()->json(['message' => 'Forbidden: You do not belong to this store.'], 403);
        }

        $granted = config('tenant_permissions.'. $membership->role, []);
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
