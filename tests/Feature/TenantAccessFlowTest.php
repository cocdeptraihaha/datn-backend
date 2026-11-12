<?php

namespace Tests\Feature;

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

        $this->getJson('http://'.$tenant->domains()->first()->domain.'/api/admin/staff')
            ->assertOk()
            ->assertJsonPath('staff.0.role', 'owner');

        $this->postJson('http://'.$tenant->domains()->first()->domain.'/api/admin/staff', [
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

        $this->getJson('http://'.$tenant->domains()->first()->domain.'/api/admin/staff')
            ->assertForbidden();

        $this->getJson('http://'.$tenant->domains()->first()->domain.'/api/admin/dashboard')
            ->assertForbidden();
    }

    public function test_unauthenticated_and_invalid_token_requests_cannot_manage_tenant_staff(): void
    {
        [$tenant] = $this->createTenantWithMember('owner');
        $existingStaff = User::factory()->create();
        $membership = UserTenant::create([
            'user_id' => $existingStaff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ]);
        $url = 'http://'.$tenant->domains()->first()->domain.'/api/admin/staff';
        $userCount = User::count();
        $membershipCount = UserTenant::where('tenant_id', $tenant->id)->count();

        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url, [
            'name' => 'Unauthorized Staff',
            'email' => 'unauthorized-staff@example.test',
            'password' => 'secure-pass-123',
        ])->assertUnauthorized();
        $this->deleteJson($url.'/'.$membership->id)->assertUnauthorized();

        $this->withToken('invalid-sanctum-token')
            ->getJson($url)
            ->assertUnauthorized();
        $this->postJson($url, [
            'name' => 'Invalid Token Staff',
            'email' => 'invalid-token-staff@example.test',
            'password' => 'secure-pass-123',
        ])->assertUnauthorized();
        $this->deleteJson($url.'/'.$membership->id)->assertUnauthorized();

        $this->assertSame($userCount, User::count());
        $this->assertSame($membershipCount, UserTenant::where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseMissing('users', ['email' => 'unauthorized-staff@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'invalid-token-staff@example.test']);
        $this->assertDatabaseHas('user_tenants', [
            'id' => $membership->id,
            'tenant_id' => $tenant->id,
            'user_id' => $existingStaff->id,
        ], config('tenancy.database.central_connection'));
    }

    public function test_staff_cannot_create_or_remove_members_and_denied_requests_have_no_side_effects(): void
    {
        [$tenant, $staff] = $this->createTenantWithMember('staff');
        $targetStaff = User::factory()->create();
        $targetMembership = UserTenant::create([
            'user_id' => $targetStaff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ]);
        $userCount = User::count();
        $membershipCount = UserTenant::where('tenant_id', $tenant->id)->count();
        Sanctum::actingAs($staff);
        $url = 'http://'.$tenant->domains()->first()->domain.'/api/admin/staff';

        $this->postJson($url, [
            'name' => 'Forbidden Staff',
            'email' => 'forbidden-staff@example.test',
            'password' => 'secure-pass-123',
        ])->assertForbidden();

        $this->deleteJson($url.'/'.$targetMembership->id)->assertForbidden();

        $this->assertSame($userCount, User::count());
        $this->assertSame($membershipCount, UserTenant::where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseMissing('users', ['email' => 'forbidden-staff@example.test']);
        $this->assertDatabaseHas('user_tenants', [
            'id' => $targetMembership->id,
            'tenant_id' => $tenant->id,
            'user_id' => $targetStaff->id,
        ], config('tenancy.database.central_connection'));
    }

    public function test_admin_cannot_remove_another_admin(): void
    {
        [$tenant, $admin] = $this->createTenantWithMember('admin');
        $anotherAdmin = User::factory()->create();
        $targetMembership = UserTenant::create([
            'user_id' => $anotherAdmin->id,
            'tenant_id' => $tenant->id,
            'role' => 'admin',
        ]);
        Sanctum::actingAs($admin);

        $this->deleteJson('http://'.$tenant->domains()->first()->domain.'/api/admin/staff/'.$targetMembership->id)
            ->assertForbidden();

        $this->assertDatabaseHas('user_tenants', [
            'id' => $targetMembership->id,
            'tenant_id' => $tenant->id,
            'user_id' => $anotherAdmin->id,
            'role' => 'admin',
        ], config('tenancy.database.central_connection'));
    }

    public function test_membership_from_another_tenant_does_not_grant_access_even_with_tenant_header(): void
    {
        [, $owner] = $this->createTenantWithMember('owner', 'store-a.localhost');
        [$tenantB] = $this->createTenantWithMember('owner', 'store-b.localhost');
        Sanctum::actingAs($owner);

        $this->withHeader('X-Tenant', 'store-a')
            ->getJson('http://'.$tenantB->domains()->first()->domain.'/api/admin/staff')
            ->assertForbidden();
    }

    public function test_store_owner_cannot_be_removed_from_the_tenant(): void
    {
        [$tenant, $owner] = $this->createTenantWithMember('owner');
        Sanctum::actingAs($owner);
        $membership = UserTenant::where('tenant_id', $tenant->id)->firstOrFail();

        $this->deleteJson('http://'.$tenant->domains()->first()->domain.'/api/admin/staff/'.$membership->id)
            ->assertUnprocessable();
    }

    public function test_invalid_login_credentials_are_rejected(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => 'unknown@example.test',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_staff_creation_rejects_weak_password_and_duplicate_email(): void
    {
        [$tenant, $owner] = $this->createTenantWithMember('owner');
        Sanctum::actingAs($owner);
        $url = 'http://'.$tenant->domains()->first()->domain.'/api/admin/staff';

        $this->postJson($url, [
            'name' => 'New Staff',
            'email' => 'new-staff@example.test',
            'password' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->postJson($url, [
            'name' => 'First Staff',
            'email' => 'new-staff@example.test',
            'password' => 'secure-pass-123',
        ])->assertCreated();

        $this->postJson($url, [
            'name' => 'Duplicate Staff',
            'email' => 'new-staff@example.test',
            'password' => 'secure-pass-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_member_from_another_tenant_cannot_be_removed(): void
    {
        [$tenantA, $ownerA] = $this->createTenantWithMember('owner', 'store-a.localhost');
        [$tenantB, $staffB] = $this->createTenantWithMember('staff', 'store-b.localhost');
        Sanctum::actingAs($ownerA);
        $membershipB = UserTenant::where('user_id', $staffB->id)->firstOrFail();

        $this->deleteJson('http://'.$tenantA->domains()->first()->domain.'/api/admin/staff/'.$membershipB->id)
            ->assertNotFound();

        $this->assertDatabaseHas('user_tenants', [
            'id' => $membershipB->id,
            'tenant_id' => $tenantB->id,
        ], config('tenancy.database.central_connection'));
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
