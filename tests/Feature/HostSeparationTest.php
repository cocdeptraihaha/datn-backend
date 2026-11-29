<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HostSeparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);
    }

    public function test_access_context_lists_all_stores_for_the_user(): void
    {
        [$tenantA, $user] = $this->tenantWithMember('owner', 'store-a.localhost');
        $tenantB = Event::fakeFor(fn () => TenantFactory::new()->create([
            'status' => 'active',
            'store_name' => 'Cửa hàng B',
        ]));
        $tenantB->domains()->create(['domain' => 'store-b.localhost']);
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenantB->id,
            'role' => 'staff',
        ]);

        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenantA->id);

        $this->getJson('http://localhost/api/admin/access-context')
            ->assertOk()
            ->assertJsonCount(2, 'data.stores')
            ->assertJsonPath('data.stores.0.id', $tenantA->id)
            ->assertJsonPath('data.stores.0.domain', 'store-a.localhost')
            ->assertJsonPath('data.stores.0.role', 'owner')
            ->assertJsonPath('data.stores.1.id', $tenantB->id)
            ->assertJsonPath('data.stores.1.name', 'Cửa hàng B')
            ->assertJsonPath('data.stores.1.domain', 'store-b.localhost')
            ->assertJsonPath('data.stores.1.role', 'staff');
    }

    public function test_tenant_host_rejects_merchant_admin_api(): void
    {
        [$tenant, $user, $domain] = $this->tenantWithMember('owner');
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson('http://'.$domain.'/api/admin/access-context')->assertNotFound();
    }

    public function test_platform_host_rejects_merchant_admin_api(): void
    {
        [$tenant, $user] = $this->tenantWithMember('owner');
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson('http://platform.localhost/api/admin/access-context')->assertNotFound();
    }

    public function test_merchant_admin_api_rejects_missing_or_foreign_membership(): void
    {
        [$tenantA, $userA] = $this->tenantWithMember('owner', 'store-a.localhost');
        [$tenantB] = $this->tenantWithMember('owner', 'store-b.localhost');

        $this->getJson('http://localhost/api/admin/access-context')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('http://localhost/api/admin/access-context')->assertForbidden();

        Sanctum::actingAs($userA);
        $this->withHeader('X-Tenant-Id', $tenantB->id)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertForbidden();

        $this->withHeader('X-Tenant-Id', $tenantA->id)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertOk()
            ->assertJsonPath('data.tenant', $tenantA->id);
    }

    public function test_merchant_auth_is_rejected_on_tenant_and_platform_registration_hosts(): void
    {
        [$tenant, $user, $domain] = $this->tenantWithMember('owner');

        $this->postJson('http://'.$domain.'/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertNotFound();

        $this->postJson('http://platform.localhost/api/auth/register', [
            'name' => 'Platform User',
            'email' => 'platform-user@example.test',
            'password' => 'secure-pass-123',
        ])->assertNotFound();

        $this->postJson('http://localhost/api/auth/register', [
            'name' => 'Root User',
            'email' => 'root-user@example.test',
            'password' => 'secure-pass-123',
        ])->assertCreated();
    }

    public function test_superadmin_login_is_allowed_on_the_platform_host(): void
    {
        $superadmin = User::factory()->create([
            'is_super_admin' => true,
            'password' => 'password',
        ]);

        $this->postJson('http://platform.localhost/api/auth/login', [
            'email' => $superadmin->email,
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['data', 'meta' => ['token']]);

        $this->postJson('http://localhost/api/auth/login', [
            'email' => $superadmin->email,
            'password' => 'password',
        ])->assertOk();
    }

    public function test_tenant_storefront_api_is_not_available_on_central_hosts(): void
    {
        [, , $domain] = $this->tenantWithMember('owner', 'storefront.localhost');

        $this->getJson('http://'.$domain.'/api/tenant-info')->assertOk();
        $this->getJson('http://localhost/api/tenant-info')->assertNotFound();
        $this->getJson('http://platform.localhost/api/tenant-info')->assertNotFound();
    }

    public function test_tenant_storefront_api_resolves_tenant_from_requested_host_header(): void
    {
        [, , $domain] = $this->tenantWithMember('owner', 'header-shop.localhost');

        // The browser calls the env API origin; the storefront hostname rides
        // along in X-Tenant-Host so the tenant can still be resolved.
        $this->withHeader('X-Tenant-Host', $domain)
            ->getJson('http://localhost/api/tenant-info')
            ->assertOk()
            ->assertJsonPath('data.domain', $domain);
    }

    public function test_requested_host_header_cannot_resolve_unknown_or_central_hosts(): void
    {
        $this->tenantWithMember('owner', 'known-shop.localhost');

        $this->withHeader('X-Tenant-Host', 'nope.localhost')
            ->getJson('http://localhost/api/tenant-info')
            ->assertNotFound();

        $this->withHeader('X-Tenant-Host', 'platform.localhost')
            ->getJson('http://localhost/api/tenant-info')
            ->assertNotFound();
    }

    private function tenantWithMember(string $role, string $domain = 'host-scope.localhost'): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $tenant->domains()->create(['domain' => $domain]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => $role,
        ]);

        return [$tenant, $user, $domain];
    }
}
