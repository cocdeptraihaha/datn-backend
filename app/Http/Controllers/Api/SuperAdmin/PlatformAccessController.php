<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformAccessController extends Controller
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = $this->permissions->effectiveRole($user);
        $raw = $this->permissions->permissions($user);
        $wildcard = in_array('*', $raw, true);
        $labels = $this->permissions->permissionLabels();

        return ApiResponse::item([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'role' => $role,
            'is_super_admin' => $this->permissions->isSuperAdmin($user),
            'wildcard' => $wildcard,
            'permissions' => $wildcard ? array_keys($labels) : $raw,
            'roles_grantable' => array_values(array_filter(
                array_keys($this->permissions->roles()),
                fn (string $roleName) => $this->permissions->canGrantRole($user, $roleName),
            )),
        ]);
    }

    public function roles(): JsonResponse
    {
        $roles = [];

        foreach ($this->permissions->roles() as $name => $granted) {
            $roles[] = [
                'name' => $name,
                'permissions' => $granted,
            ];
        }

        return ApiResponse::item([
            'roles' => $roles,
            'permissions' => $this->permissions->permissionLabels(),
        ]);
    }
}
