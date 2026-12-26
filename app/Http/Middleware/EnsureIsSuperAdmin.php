<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsSuperAdmin
{
    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = ($request->getUserResolver())(null);

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user instanceof User && $user->isLocked()) {
            return response()->json([
                'message' => 'Tài khoản đã bị khóa.',
                'code' => 'account_locked',
            ], 403);
        }

        if (! ($user instanceof User) || ! $this->permissions->isPlatformUser($user)) {
            if ($user instanceof User) {
                $this->audit->denied($user, 'platform.access_denied', 'Forbidden: Super Admin access required.', [
                    'method' => $request->method(),
                    'path' => $request->path(),
                ]);
            }

            return response()->json([
                'message' => 'Forbidden: Super Admin access required.',
            ], 403);
        }

        return $next($request);
    }
}
