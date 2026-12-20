<?php

namespace Tests\Feature;

use App\Mail\StaffInvitationMail;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TenantApiTestCase;

class StaffInvitationFlowTest extends TenantApiTestCase
{
    public function test_staff_groups_cover_the_staff_allowlist_exactly(): void
    {
        $union = [];

        foreach (config('tenant_permissions.staff_groups') as $group) {
            $union = array_merge($union, $group['permissions']);
        }

        $union = array_values(array_unique($union));
        $staff = config('tenant_permissions.staff');
        sort($union);
        sort($staff);

        $this->assertSame($staff, $union);
    }

    public function test_acceptance_prefers_current_root_subdomain_over_old_domain(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.central_domains' => ['tenantify.id.vn', 'platform.localhost', '127.0.0.1'],
        ]);

        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->domains()->create(['domain' => 'preferred-staff.tenantify.id.vn']);
        Mail::fake();

        $this->invite('domain@example.test', ['orders'])->assertCreated();
        $token = $this->tokenFor('domain@example.test');

        $this->accept($token, 'domain@example.test')
            ->assertOk()
            ->assertJsonPath('data.domain', 'preferred-staff.tenantify.id.vn');
    }

    public function test_invitation_stays_pending_without_creating_a_membership(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        Mail::fake();

        $response = $this->invite('pending@example.test', ['orders', 'crm'])->assertCreated();

        $this->assertArrayNotHasKey('token', $response->json('data'));
        $this->assertArrayNotHasKey('token_hash', $response->json('data'));

        $invitation = StaffInvitation::where('email', 'pending@example.test')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            StaffPermissionCatalog::permissionsForGroups(['orders', 'crm']),
            $invitation->permissions,
        );
        $this->assertNotNull($invitation->last_sent_at);

        $this->assertDatabaseMissing('user_tenants', [
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ], $this->central());
        $this->assertDatabaseMissing('users', ['email' => 'pending@example.test']);

        $this->getJson($this->adminUrl('admin/staff/invitations'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'pending');
    }

    public function test_accept_creates_the_membership_exactly_once_with_selected_permissions(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        Mail::fake();

        $this->invite('accept@example.test', ['catalog'])->assertCreated();
        $token = $this->tokenFor('accept@example.test');

        $this->accept($token, 'accept@example.test')
            ->assertOk()
            ->assertJsonPath('data.role', 'staff')
            ->assertJsonStructure(['data', 'meta' => ['token', 'expires_at']]);

        $user = User::where('email', 'accept@example.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);

        $membership = UserTenant::where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();
        $this->assertEqualsCanonicalizing(
            StaffPermissionCatalog::permissionsForGroups(['catalog']),
            $membership->permissions,
        );
        $this->assertNotNull(StaffInvitation::where('email', 'accept@example.test')->firstOrFail()->accepted_at);

        $this->accept($token, 'accept@example.test')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');

        $this->assertSame(
            1,
            UserTenant::where('tenant_id', $tenant->id)->where('role', 'staff')->count(),
        );
    }

    public function test_expired_stale_and_revoked_tokens_are_rejected_and_resend_rotates(): void
    {
        $this->actingAsTenantRole('owner');
        Mail::fake();

        $this->invite('rotate@example.test', ['orders'])->assertCreated();
        $staleToken = $this->tokenFor('rotate@example.test');
        $invitation = StaffInvitation::where('email', 'rotate@example.test')->firstOrFail();
        $invitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->accept($staleToken, 'rotate@example.test')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');

        $this->postJson($this->adminUrl('admin/staff/invitations/'.$invitation->id.'/resend'))
            ->assertOk();

        $rotatedToken = $this->tokenFor('rotate@example.test');
        $this->assertNotSame($staleToken, $rotatedToken);

        $this->accept($staleToken, 'rotate@example.test')->assertUnprocessable();
        $this->accept($rotatedToken, 'rotate@example.test')->assertOk();

        $this->invite('revoked@example.test', ['orders'])->assertCreated();
        $revoked = StaffInvitation::where('email', 'revoked@example.test')->firstOrFail();
        $revokedToken = $this->tokenFor('revoked@example.test');

        $this->deleteJson($this->adminUrl('admin/staff/invitations/'.$revoked->id))->assertOk();

        $this->accept($revokedToken, 'revoked@example.test')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');
    }

    public function test_existing_merchant_authenticates_with_current_password_and_keeps_it(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        Mail::fake();
        $existing = User::factory()->create(['email' => 'Existing@Example.test']);

        $this->invite('existing@example.test', ['inventory'])->assertCreated();
        $token = $this->tokenFor('existing@example.test');

        $this->accept($token, 'existing@example.test', 'wrong-pass-123')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->accept($token, 'existing@example.test', 'password')->assertOk();

        $this->assertTrue(Hash::check('password', $existing->fresh()->password));
        $this->assertSame(
            1,
            UserTenant::where('user_id', $existing->id)->where('tenant_id', $tenant->id)->count(),
        );
    }

    public function test_owner_updates_staff_permissions_but_staff_cannot_manage_membership(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $staff = User::factory()->create();
        $membership = UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => StaffPermissionCatalog::permissionsForGroups(['orders']),
        ]);

        $this->putJson($this->adminUrl('admin/staff/'.$membership->id), ['groups' => ['crm']])
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            StaffPermissionCatalog::permissionsForGroups(['crm']),
            $membership->fresh()->permissions,
        );

        $this->actingAsTenantRole('staff');

        $this->getJson($this->adminUrl('admin/staff/invitations'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Forbidden',
            'email' => 'forbidden@example.test',
            'groups' => ['orders'],
        ])->assertForbidden();
        $this->putJson($this->adminUrl('admin/staff/'.$membership->id), ['groups' => ['orders']])
            ->assertForbidden();
    }

    public function test_invitations_and_memberships_are_scoped_to_the_current_tenant(): void
    {
        [$tenantB] = $this->actingAsTenantRole('owner');
        $memberUser = User::factory()->create();
        $memberB = UserTenant::create([
            'user_id' => $memberUser->id,
            'tenant_id' => $tenantB->id,
            'role' => 'staff',
            'permissions' => StaffPermissionCatalog::permissionsForGroups(['orders']),
        ]);
        $invitationB = StaffInvitation::create([
            'tenant_id' => $tenantB->id,
            'email' => 'tenant-b@example.test',
            'name' => 'Tenant B Staff',
            'permissions' => StaffPermissionCatalog::permissionsForGroups(['orders']),
            'token_hash' => hash('sha256', 'tenant-b-token'),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/staff/invitations/'.$invitationB->id.'/resend'))
            ->assertNotFound();
        $this->deleteJson($this->adminUrl('admin/staff/invitations/'.$invitationB->id))
            ->assertNotFound();
        $this->putJson($this->adminUrl('admin/staff/'.$memberB->id), ['groups' => ['orders']])
            ->assertNotFound();
        $this->deleteJson($this->adminUrl('admin/staff/'.$memberB->id))
            ->assertNotFound();

        $this->assertDatabaseHas('user_tenants', [
            'id' => $memberB->id,
            'tenant_id' => $tenantB->id,
        ], $this->central());
    }

    public function test_explicit_empty_permissions_never_fall_back_to_the_role_allowlist(): void
    {
        [$tenant, $staff] = $this->actingAsTenantRole('staff');
        $membership = UserTenant::where('user_id', $staff->id)
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $membership->forceFill(['permissions' => []])->save();

        $this->getJson($this->adminUrl('admin/products'))->assertForbidden();
        $context = $this->getJson($this->adminUrl('admin/access-context'))->assertOk();
        $this->assertSame([], $context->json('data.permissions'));

        $membership->forceFill(['permissions' => null])->save();
        $this->getJson($this->adminUrl('admin/products'))->assertOk();
    }

    public function test_roles_and_arbitrary_capabilities_are_rejected(): void
    {
        $this->actingAsTenantRole('owner');
        Mail::fake();

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Escalate',
            'email' => 'escalate@example.test',
            'groups' => ['orders'],
            'role' => 'owner',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Escalate',
            'email' => 'escalate@example.test',
            'groups' => ['orders'],
            'permissions' => ['*'],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions');

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Escalate',
            'email' => 'escalate@example.test',
            'groups' => ['god-mode'],
        ])->assertUnprocessable()->assertJsonValidationErrors('groups.0');

        $this->assertSame(0, StaffInvitation::count());
        $this->assertDatabaseMissing('users', ['email' => 'escalate@example.test']);
    }

    public function test_queue_failure_keeps_the_invitation_pending_for_resend(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('queue unavailable'));

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Retry Staff',
            'email' => 'retry@example.test',
            'groups' => ['orders'],
        ])->assertStatus(502);

        $invitation = StaffInvitation::where('email', 'retry@example.test')->firstOrFail();
        $this->assertNull($invitation->last_sent_at);
        $this->assertDatabaseMissing('user_tenants', [
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ], $this->central());
    }

    private function invite(string $email, array $groups, string $name = 'Nhân viên mới')
    {
        return $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => $name,
            'email' => $email,
            'groups' => $groups,
        ]);
    }

    private function accept(string $token, string $email, string $password = 'new-secret-pass', ?string $confirmation = null)
    {
        return $this->postJson($this->adminUrl('auth/staff-invitations/accept'), [
            'token' => $token,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation ?? $password,
        ]);
    }

    private function tokenFor(string $email): string
    {
        $mail = Mail::queued(StaffInvitationMail::class)
            ->reverse()
            ->first(fn (StaffInvitationMail $candidate) => $candidate->email === $email);

        $this->assertNotNull($mail, "Không có email mời nào cho {$email}.");

        return $mail->token;
    }

    private function central(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
