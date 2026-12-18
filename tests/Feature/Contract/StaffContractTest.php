<?php

namespace Tests\Feature\Contract;

use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class StaffContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const STAFF_KEYS = [
        'id',
        'user_id',
        'tenant_id',
        'role',
        'permissions',
        'groups',
        'created_at',
        'updated_at',
        'user',
    ];

    public function test_index_returns_a_data_list_of_memberships(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->getJson($this->adminUrl('admin/staff'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, self::STAFF_KEYS);
        $response->assertJsonPath('data.0.role', 'owner');

        $this->assertIsBool($response->json('data.0.user.is_super_admin'));

        $this->assertNull($response->json('data.0.permissions'));
        $this->assertNull($response->json('data.0.groups'));
    }

    public function test_direct_account_creation_route_is_retired(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/staff'), [
            'name' => 'Nhân viên',
            'email' => 'nhanvien@example.test',
            'password' => 'secure-pass-123',
        ])->assertStatus(405);
    }

    public function test_invitation_rejects_an_email_that_is_already_a_store_member(): void
    {
        [, $owner] = $this->actingAsTenantRole('owner');
        Mail::fake();

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Trùng thành viên',
            'email' => $owner->email,
            'groups' => ['orders'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);
    }

    public function test_destroy_keeps_owner_rejection_and_staff_removal(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');

        $ownerMembershipId = $this->getJson($this->adminUrl('admin/staff'))->json('data.0.id');
        $this->deleteJson($this->adminUrl('admin/staff/'.$ownerMembershipId))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The store owner cannot be removed.');

        $this->assertDatabaseHas('user_tenants', ['id' => $ownerMembershipId]);

        $staff = UserTenant::create([
            'user_id' => User::factory()->create()->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ]);

        $this->deleteJson($this->adminUrl('admin/staff/'.$staff->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Member removed from this store.']);

        $this->assertDatabaseMissing('user_tenants', ['id' => $staff->id]);
    }

    public function test_staff_cannot_manage_members(): void
    {
        [$tenant] = $this->actingAsTenantRole('staff');
        $target = User::factory()->create();
        $targetMembership = UserTenant::create([
            'user_id' => $target->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
        ]);
        $userCount = User::count();
        $membershipCount = UserTenant::where('tenant_id', $tenant->id)->count();

        $this->getJson($this->adminUrl('admin/staff'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/dashboard'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'X',
            'email' => 'x@example.test',
            'groups' => ['orders'],
        ])->assertForbidden();
        $this->deleteJson($this->adminUrl('admin/staff/'.$targetMembership->id))->assertForbidden();

        $this->assertSame($userCount, User::count());
        $this->assertSame($membershipCount, UserTenant::where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseMissing('users', ['email' => 'x@example.test']);
        $this->assertDatabaseHas('user_tenants', [
            'id' => $targetMembership->id,
            'tenant_id' => $tenant->id,
            'user_id' => $target->id,
        ]);
    }
}
