<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InitializeTenancyForAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = ($request->getUserResolver())(null);

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $user instanceof User) {
            return response()->json(['message' => 'Forbidden: Merchant access required.'], 403);
        }

        if ($user->isLocked()) {
            return response()->json([
                'message' => 'Tài khoản đã bị khóa.',
                'code' => 'account_locked',
            ], 403);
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

        $request->attributes->set('tenant_membership', $membership);

        tenancy()->initialize($tenant);

        try {
            return $next($request);
        } finally {
            tenancy()->end();
        }
    }
}
