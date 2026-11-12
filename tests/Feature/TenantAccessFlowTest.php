<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantAccessFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // These feature tests exercise host-to-tenant resolution without creating tenant DB files.
        config(['tenancy.bootstrappers' => []]);
    }

    public function test_login_and_me_return_the_users_tenant_membership(): void
    {
        [$tenant, $user] = $this->createTenantWithMember('owner');

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('user.tenants.0.id', $tenant->id)
            ->assertJsonPath('user.tenants.0.pivot.role', 'owner');

        $this->withToken($login->json('token'))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_owner_can_list_members_and_create_a_staff_account(): void
    {
        [$tenant, $owner] = $this->createTenantWithMember('owner');
        Sanctum::actingAs($owner);

        $this->withServerVariables(['HTTP_HOST' => $tenant->domains()->first()->domain])
            ->getJson('/api/admin/staff')
            ->assertOk()
            ->assertJsonPath('staff.0.role', 'owner');

        $this->withServerVariables(['HTTP_HOST' => $tenant->domains()->first()->domain])
            ->postJson('/api/admin/staff', [
                'name' => 'Store Staff',
                'email' => 'staff@example.test',
                'password' => 'secure-pass-123',
            ])
            ->assertCreated()
            ->assertJsonPath('staff.role', 'staff')
            ->assertJsonPath('staff.user.email', 'staff@example.test');

        $this->assertDatabaseHas('user_tenants', [
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ], config('tenancy.database.central_connection'));
    }

    public function test_staff_cannot_manage_members_or_access_revenue_dashboard(): void
    {
        [$tenant, $staff] = $this->createTenantWithMember('staff');
        Sanctum::actingAs($staff);

        $this->withServerVariables(['HTTP_HOST' => $tenant->domains()->first()->domain])
            ->getJson('/api/admin/staff')
            ->assertForbidden();

        $this->withServerVariables(['HTTP_HOST' => $tenant->domains()->first()->domain])
            ->getJson('/api/admin/dashboard')
            ->assertForbidden();
    }

    public function test_membership_from_another_tenant_does_not_grant_access_even_with_tenant_header(): void
    {
        [, $owner] = $this->createTenantWithMember('owner', 'store-a.localhost');
        [$tenantB] = $this->createTenantWithMember('owner', 'store-b.localhost');
        Sanctum::actingAs($owner);

        $this->withServerVariables(['HTTP_HOST' => $tenantB->domains()->first()->domain])
            ->withHeader('X-Tenant', 'store-a')
            ->getJson('/api/admin/staff')
            ->assertForbidden();
    }

    public function test_store_owner_cannot_be_removed_from_the_tenant(): void
    {
        [$tenant, $owner] = $this->createTenantWithMember('owner');
        Sanctum::actingAs($owner);
        $membership = UserTenant::where('tenant_id', $tenant->id)->firstOrFail();

        $this->withServerVariables(['HTTP_HOST' => $tenant->domains()->first()->domain])
            ->deleteJson('/api/admin/staff/'.$membership->id)
            ->assertUnprocessable();
    }

    private function createTenantWithMember(string $role, string $domain = 'store-a.localhost'): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $tenant->domains()->create(['domain' => $domain]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => $role,
        ]);

        return [$tenant, $user];
    }
}
