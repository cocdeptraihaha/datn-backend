<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Platform\PlatformPermissionService;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'users.view');
    }

    public function view(User $user, User $target): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'users.view');
    }

    public function create(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'users.manage');
    }

    public function update(User $user, User $target): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'users.manage');
    }

    public function delete(User $user, User $target): bool
    {
        return false;
    }
}
