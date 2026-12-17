<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\SupportAccessService;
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

        if ($user instanceof User && $user->isLocked()) {
            return response()->json([
                'message' => 'Tài khoản đã bị khóa.',
                'code' => 'account_locked',
            ], 403);
        }

        $supportHeader = $request->header('X-Support-Session');

        if (is_string($supportHeader) && $supportHeader !== '') {
            $session = $user instanceof User
                ? app(SupportAccessService::class)->resolveActive($user, (int) $supportHeader, (string) $request->header('X-Tenant-Id', ''))
                : null;

            if ($session === null) {
                return response()->json([
                    'message' => 'Phiên truy cập hỗ trợ không hợp lệ, đã hết hạn hoặc đã kết thúc.',
                    'code' => 'support_access_expired',
                ], 403);
            }

            $tenant = Tenant::query()->find($session->tenant_id);

            if ($tenant === null) {
                return response()->json(['message' => 'Không tìm thấy cửa hàng của phiên hỗ trợ.'], 404);
            }

            $membership = new UserTenant([
                'user_id' => $user->id,
                'tenant_id' => $tenant->id,
                'role' => 'owner',
            ]);
            $membership->id = null;

            $request->attributes->set('tenant_membership', $membership);
            $request->attributes->set('support_access_session', $session);

            tenancy()->initialize($tenant);

            try {
                return $next($request);
            } finally {
                tenancy()->end();
            }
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
