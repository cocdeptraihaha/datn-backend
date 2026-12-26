<?php

namespace Tests\Feature;

use App\Mail\StaffInvitationMail;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantAccessFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);
    }

    public function test_login_and_me_return_the_users_tenant_membership(): void
    {
        [$tenant, $user] = $this->createTenantWithMember('owner');

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.tenants.0.id', $tenant->id)
            ->assertJsonPath('data.tenants.0.pivot.role', 'owner');

        $this->withToken($login->json('meta.token'))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_owner_can_list_members_and_invite_a_staff_account(): void
    {
        [$tenant, $owner] = $this->createTenantWithMember('owner');
        $plan = Plan::create([
            'name' => 'Staff invitation fixture', 'slug' => 'staff-invitation-fixture',
            'price' => 100000, 'interval' => 'month', 'is_active' => true,
            'limits' => ['max_staff' => 1],
        ]);
        Subscription::create([
            'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        Mail::fake();
        Sanctum::actingAs($owner);

        $this->getJson('/api/admin/staff')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'owner');

        $response = $this->postJson('/api/admin/staff/invitations', [
            'name' => 'Store Staff',
            'email' => 'staff@example.test',
            'groups' => ['orders'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'staff@example.test')
            ->assertJsonPath('data.status', 'pending');

        $this->assertArrayNotHasKey('token', $response->json('data'));
        $this->assertArrayNotHasKey('token_hash', $response->json('data'));

        $this->assertDatabaseMissing('user_tenants', [
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ], config('tenancy.database.central_connection'));
        $this->assertDatabaseMissing('users', ['email' => 'staff@example.test']);

        Mail::assertQueued(StaffInvitationMail::class, fn (StaffInvitationMail $mail) => $mail->email === 'staff@example.test');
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
        $url = '/api/admin/staff';
        $userCount = User::count();
        $membershipCount = UserTenant::where('tenant_id', $tenant->id)->count();

        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url.'/invitations', [
            'name' => 'Unauthorized Staff',
            'email' => 'unauthorized-staff@example.test',
            'groups' => ['orders'],
        ])->assertUnauthorized();
        $this->deleteJson($url.'/'.$membership->id)->assertUnauthorized();

        $this->withToken('invalid-sanctum-token')
            ->getJson($url)
            ->assertUnauthorized();
        $this->postJson($url.'/invitations', [
            'name' => 'Invalid Token Staff',
            'email' => 'invalid-token-staff@example.test',
            'groups' => ['orders'],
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

        $this->deleteJson('/api/admin/staff/'.$targetMembership->id)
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

        $this->withHeader('X-Tenant-Id', $tenantB->id)
            ->getJson('/api/admin/staff')
            ->assertForbidden();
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
