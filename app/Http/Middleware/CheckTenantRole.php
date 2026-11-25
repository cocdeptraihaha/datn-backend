<?php

namespace App\Http\Middleware;

use App\Models\UserTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckTenantRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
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

        $userTenant = $request->attributes->get('tenant_membership');

        if (! $userTenant instanceof UserTenant || $userTenant->tenant_id !== $tenantId) {
            $userTenant = UserTenant::where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->first();
        }

        if (! $userTenant) {
            return response()->json(['message' => 'Forbidden: You do not belong to this store.'], 403);
        }

        if (! empty($roles)) {
            $allowedRoles = [];
            foreach ($roles as $role) {
                foreach (explode(',', (string) $role) as $r) {
                    $trimmed = trim($r);
                    if ($trimmed !== '') {
                        $allowedRoles[] = $trimmed;
                    }
                }
            }

            if (! in_array((string) $userTenant->role, $allowedRoles, true)) {
                return response()->json([
                    'message' => 'Forbidden: Insufficient role permissions.',
                    'current_role' => $userTenant->role,
                    'allowed_roles' => $allowedRoles,
                ], 403);
            }
        }

        return $next($request);
    }
}
