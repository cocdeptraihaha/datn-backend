<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MerchantRegistrationOtp;
use Tests\TestCase;

class HostSeparationTest extends TestCase
{
    use MerchantRegistrationOtp, RefreshDatabase;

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
        Mail::fake();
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

        $this->postJson('http://platform.localhost/api/auth/register/otp', [
            'email' => 'platform-user@example.test',
        ])->assertNotFound();

        $otp = $this->requestMerchantRegistrationOtp('root-user@example.test');

        $this->postJson('http://localhost/api/auth/register', [
            'name' => 'Root User',
            'email' => 'root-user@example.test',
            'password' => 'secure-pass-123',
            'otp' => $otp,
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

    public function test_api_host_serves_merchant_admin_and_auth_apis(): void
    {
        $this->configureApiDomainHosts();
        [$tenant, $user] = $this->tenantWithMember('owner', 'store-a.tenantify.id.vn');
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson('https://api.tenantify.id.vn/api/admin/access-context')
            ->assertOk()
            ->assertJsonPath('data.tenant', $tenant->id);

        $this->postJson('https://api.tenantify.id.vn/api/auth/logout')->assertOk();
        $this->postJson('https://api.tenantify.id.vn/api/auth/login', [])->assertUnprocessable();
    }

    public function test_api_host_accepts_platform_scope_without_skipping_authentication(): void
    {
        $this->configureApiDomainHosts();

        $this->getJson('https://api.tenantify.id.vn/api/superadmin/access-context')
            ->assertUnauthorized();
    }

    public function test_api_host_denies_merchants_and_allows_superadmins_on_superadmin_api(): void
    {
        $this->configureApiDomainHosts();
        [$tenant, $merchant] = $this->tenantWithMember('owner', 'store-a.tenantify.id.vn');
        Sanctum::actingAs($merchant);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson('https://api.tenantify.id.vn/api/superadmin/access-context')
            ->assertForbidden();

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);

        $this->getJson('https://api.tenantify.id.vn/api/superadmin/access-context')
            ->assertOk()
            ->assertJsonPath('data.role', 'super_admin')
            ->assertJsonPath('data.is_super_admin', true);
    }

    public function test_api_host_rejects_tenant_and_unknown_hosts_for_admin_api(): void
    {
        $this->configureApiDomainHosts();
        [$tenant, $user] = $this->tenantWithMember('owner', 'store-a.tenantify.id.vn');
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson('https://store-a.tenantify.id.vn/api/admin/access-context')
            ->assertNotFound();

        $this->getJson('https://evil.example.com/api/admin/access-context')
            ->assertNotFound();
    }

    public function test_storefront_api_resolves_tenant_from_requested_host_on_api_host(): void
    {
        $this->configureApiDomainHosts();
        [, , $domain] = $this->tenantWithMember('owner', 'shop-a.tenantify.id.vn');

        $this->getJson('https://api.tenantify.id.vn/api/tenant-info')
            ->assertNotFound();

        $this->withHeader('X-Tenant-Host', $domain)
            ->getJson('https://api.tenantify.id.vn/api/tenant-info')
            ->assertOk()
            ->assertJsonPath('data.domain', $domain);
    }

    private function configureApiDomainHosts(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.platform_domain' => 'platform.tenantify.id.vn',
            'tenancy.api_domain' => 'api.tenantify.id.vn',
            'tenancy.central_domains' => [
                'tenantify.id.vn',
                'platform.tenantify.id.vn',
                'api.tenantify.id.vn',
                '127.0.0.1',
            ],
        ]);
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
