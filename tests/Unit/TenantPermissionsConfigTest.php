<?php

namespace Tests\Unit;

use Tests\TestCase;

class TenantPermissionsConfigTest extends TestCase
{
    public function test_owner_and_admin_keep_full_access_while_staff_is_restricted(): void
    {
        $permissions = config('tenant_permissions');

        $this->assertSame(['*'], $permissions['owner']);
        $this->assertSame(['*'], $permissions['admin']);
        $this->assertContains('products.view', $permissions['staff']);
        $this->assertContains('orders.view', $permissions['staff']);
        $this->assertContains('site_pages.manage', $permissions['staff']);
        $this->assertNotContains('*', $permissions['staff']);
        $this->assertNotContains('staff.manage', $permissions['staff']);
        $this->assertNotContains('dashboard.view', $permissions['staff']);
    }
}
