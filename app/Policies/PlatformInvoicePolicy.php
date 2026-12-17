<?php

namespace App\Policies;

use App\Models\PlatformInvoice;
use App\Models\User;
use App\Services\Platform\PlatformPermissionService;

class PlatformInvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'billing.view');
    }

    public function view(User $user, PlatformInvoice $invoice): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'billing.view');
    }

    public function create(User $user): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'billing.manage');
    }

    public function update(User $user, PlatformInvoice $invoice): bool
    {
        return app(PlatformPermissionService::class)->allows($user, 'billing.manage');
    }

    public function delete(User $user, PlatformInvoice $invoice): bool
    {
        return false;
    }
}
