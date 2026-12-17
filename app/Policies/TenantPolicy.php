<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\PlatformPermissionService;

class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'tenants.view');
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'tenants.view');
    }

    public function create(User $user): bool
    {
        // Shops must be created through the shared provisioning flow so owner,
        // domain and subscription are never left incomplete.
        return false;
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'tenants.manage');
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return false;
    }
}
