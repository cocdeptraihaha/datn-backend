<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformPermission
{
    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Forbidden: Super Admin access required.'], 403);
        }

        if (! $this->permissions->allows($user, $permission)) {
            if ($this->permissions->isPlatformUser($user)) {
                $this->audit->denied($user, 'permission.denied', "Thiếu quyền {$permission}", [
                    'permission' => $permission,
                    'method' => $request->method(),
                    'path' => $request->path(),
                ]);
            }

            return response()->json([
                'message' => 'Forbidden: Insufficient platform permissions.',
                'required_permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
