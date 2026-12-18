<?php

namespace Tests\Feature\Contract;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

/**
 * Khoá envelope của `/api/admin/access-context`.
 *
 * Frontend đọc `response.data.data` qua `unwrapData()`; khi controller còn
 * trả payload phẳng, `permissions` rỗng và toàn bộ nav của sidebar bị filter
 * mất (chỉ còn logo/footer).
 */
class AdminAccessContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const ACCESS_KEYS = [
        'tenant',
        'name',
        'domain',
        'role',
        'permissions',
        'stores',
    ];

    public function test_access_context_is_wrapped_in_the_data_envelope(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $response = $this->getJson($this->adminUrl('admin/access-context'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, self::ACCESS_KEYS);
        $response->assertJsonPath('data.role', 'owner');
        $response->assertJsonPath('data.domain', $domain);
        $response->assertJsonPath('data.stores.0.role', 'owner');
    }

    public function test_access_context_prefers_current_root_subdomain_over_old_domain(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.central_domains' => ['tenantify.id.vn', 'platform.localhost', '127.0.0.1'],
        ]);

        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->domains()->create(['domain' => 'preferred-shop.tenantify.id.vn']);

        $this->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()
            ->assertJsonPath('data.domain', 'preferred-shop.tenantify.id.vn')
            ->assertJsonPath('data.stores.0.domain', 'preferred-shop.tenantify.id.vn');
    }

    public function test_staff_permissions_are_scoped_inside_data(): void
    {
        $this->actingAsTenantRole('staff');

        $response = $this->getJson($this->adminUrl('admin/access-context'))->assertOk();

        $response->assertJsonFragment(['site_pages.manage']);
        $response->assertJsonMissing(['staff.manage']);
    }

    public function test_each_store_option_uses_that_memberships_role_and_groups(): void
    {
        $user = User::factory()->create();

        $ownerStore = $this->attachMembership($user, 'owner-a.localhost', 'owner');
        $ordersStore = $this->attachMembership(
            $user,
            'staff-b.localhost',
            'staff',
            StaffPermissionCatalog::permissionsForGroups(['orders']),
        );
        $designStore = $this->attachMembership(
            $user,
            'staff-c.localhost',
            'staff',
            StaffPermissionCatalog::permissionsForGroups(['design']),
        );
        $legacyStore = $this->attachMembership($user, 'legacy-d.localhost', 'staff');
        $emptyStore = $this->attachMembership($user, 'empty-e.localhost', 'staff', []);

        Sanctum::actingAs($user);

        $response = $this->withHeader('X-Tenant-Id', $ownerStore->id)
            ->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()
            ->assertJsonPath('data.role', 'owner');

        $stores = collect($response->json('data.stores'))->keyBy('id');

        // Roles and groups come from each membership, not from the selected store.
        $this->assertSame('owner', $stores[$ownerStore->id]['role']);
        $this->assertNull($stores[$ownerStore->id]['groups']);
        $this->assertSame('staff', $stores[$ordersStore->id]['role']);
        $this->assertSame(['orders'], $stores[$ordersStore->id]['groups']);
        $this->assertSame(['design'], $stores[$designStore->id]['groups']);
        $this->assertNull($stores[$legacyStore->id]['groups']);
        $this->assertSame([], $stores[$emptyStore->id]['groups']);

        // The selected membership scopes permissions to its own store only.
        $ordersContext = $this->withHeader('X-Tenant-Id', $ordersStore->id)
            ->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()
            ->assertJsonPath('data.role', 'staff');

        $this->assertContains('orders.view', $ordersContext->json('data.permissions'));
        $this->assertNotContains('site_pages.manage', $ordersContext->json('data.permissions'));

        $designContext = $this->withHeader('X-Tenant-Id', $designStore->id)
            ->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()
            ->assertJsonPath('data.role', 'staff');

        $this->assertContains('site_pages.manage', $designContext->json('data.permissions'));
        $this->assertNotContains('orders.view', $designContext->json('data.permissions'));

        // Authorization follows the selected membership, never a frontend badge.
        $this->withHeader('X-Tenant-Id', $ordersStore->id)
            ->getJson($this->adminUrl('admin/staff'))
            ->assertForbidden();
        $this->withHeader('X-Tenant-Id', $designStore->id)
            ->getJson($this->adminUrl('admin/dashboard'))
            ->assertForbidden();
    }

    private function attachMembership(User $user, string $domain, string $role, ?array $permissions = null): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $tenant->domains()->create(['domain' => $domain]);

        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permissions' => $permissions,
        ]);

        return $tenant;
    }
}
