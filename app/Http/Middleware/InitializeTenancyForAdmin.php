<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\UserTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InitializeTenancyForAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tenantId = $request->header('X-Tenant-Id');
        $query = UserTenant::query()->where('user_id', $user->id);

        if (is_string($tenantId) && $tenantId !== '') {
            $query->where('tenant_id', $tenantId);
        }

        $membership = $query->orderBy('created_at')->first();

        if (! $membership) {
            return response()->json(['message' => 'Forbidden: You do not belong to this store.'], 403);
        }

        $tenant = Tenant::query()->find($membership->tenant_id);

        if (! $tenant) {
            return response()->json(['message' => 'Forbidden: You do not belong to this store.'], 403);
        }

        // Reused by the role/permission middleware so the membership table is
        // queried once per request instead of three times.
        $request->attributes->set('tenant_membership', $membership);

        tenancy()->initialize($tenant);

        try {
            return $next($request);
        } finally {
            tenancy()->end();
        }
    }
}
