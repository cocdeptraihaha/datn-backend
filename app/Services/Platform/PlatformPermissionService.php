<?php

namespace App\Services\Platform;

use App\Models\User;

class PlatformPermissionService
{
    /**
     * @return array<string, array<int, string>>
     */
    public function roles(): array
    {
        return (array) config('platform_rbac.roles', []);
    }

    /**
     * @return array<string, string>
     */
    public function permissionLabels(): array
    {
        return (array) config('platform_rbac.permissions', []);
    }

    public function effectiveRole(?User $user): ?string
    {
        if (! $user instanceof User) {
            return null;
        }

        $role = $user->platform_role;

        if (is_string($role) && array_key_exists($role, $this->roles())) {
            return $role;
        }

        return (bool) $user->is_super_admin ? 'super_admin' : null;
    }

    public function isPlatformUser(?User $user): bool
    {
        return $this->effectiveRole($user) !== null;
    }

    /**
     * @return array<int, string>
     */
    public function permissions(User $user): array
    {
        $role = $this->effectiveRole($user);

        if ($role === null) {
            return [];
        }

        return array_values((array) ($this->roles()[$role] ?? []));
    }

    public function isSuperAdmin(User $user): bool
    {
        return $this->effectiveRole($user) === 'super_admin';
    }

    public function allows(User $user, string $permission): bool
    {
        if (! $this->isPlatformUser($user)) {
            return false;
        }

        $granted = $this->permissions($user);

        return in_array('*', $granted, true) || in_array($permission, $granted, true);
    }

    public function canGrantRole(User $actor, string $role): bool
    {
        $roles = $this->roles();

        if (! array_key_exists($role, $roles)) {
            return false;
        }

        $actorPermissions = $this->permissions($actor);

        if (in_array('*', $actorPermissions, true)) {
            return true;
        }

        $target = (array) $roles[$role];

        if (in_array('*', $target, true)) {
            return false;
        }

        return array_diff($target, $actorPermissions) === [];
    }

    public function hasAnotherSuperAdmin(int $excludeUserId): bool
    {
        return User::query()
            ->whereKeyNot($excludeUserId)
            ->whereNull('locked_at')
            ->where(function ($query) {
                $query->where('platform_role', 'super_admin')
                    ->orWhere(function ($inner) {
                        $inner->whereNull('platform_role')->where('is_super_admin', true);
                    });
            })
            ->exists();
    }
}
