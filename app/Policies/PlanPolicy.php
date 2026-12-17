<?php

namespace App\Policies;

use App\Models\Plan;
use App\Models\User;
use App\Services\Platform\PlatformPermissionService;

class PlanPolicy
{
    public function viewAny(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'subscriptions.view');
    }

    public function view(User $user, Plan $plan): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'subscriptions.view');
    }

    public function create(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'subscriptions.manage');
    }

    public function update(User $user, Plan $plan): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'subscriptions.manage');
    }

    public function delete(User $user, Plan $plan): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'subscriptions.manage');
    }
}
