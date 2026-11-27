<?php

namespace Tests\Feature\Contract;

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
    }

    public function test_store_returns_the_membership_inside_data(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/staff'), [
            'name' => 'Nhân viên',
            'email' => 'nhanvien@example.test',
            'password' => 'secure-pass-123',
        ])->assertCreated();

        $response->assertJsonPath('message', 'Staff account created successfully.');
        $this->assertJsonKeys($response, self::STAFF_KEYS);
        $response->assertJsonPath('data.role', 'staff');
        $response->assertJsonPath('data.user.email', 'nhanvien@example.test');
        // `is_super_admin` phải là boolean thật.
        $response->assertJsonPath('data.user.is_super_admin', false);
    }

    public function test_store_rejects_a_duplicate_email_across_the_central_users(): void
    {
        $this->actingAsTenantRole('owner');

        $payload = [
            'name' => 'Trùng',
            'email' => 'trung@example.test',
            'password' => 'secure-pass-123',
        ];

        $this->postJson($this->adminUrl('admin/staff'), $payload)->assertCreated();
        $this->postJson($this->adminUrl('admin/staff'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_store_rejects_a_weak_password(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/staff'), [
            'name' => 'Yếu',
            'email' => 'yeu@example.test',
            'password' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);
    }

    public function test_destroy_keeps_its_three_distinct_status_codes(): void
    {
        $this->actingAsTenantRole('owner');

        // 422: không thể xoá owner.
        $ownerMembershipId = $this->getJson($this->adminUrl('admin/staff'))->json('data.0.id');
        $this->deleteJson($this->adminUrl('admin/staff/'.$ownerMembershipId))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The store owner cannot be removed.');

        // Bị từ chối thì membership phải còn nguyên (không side effect).
        $this->assertDatabaseHas('user_tenants', ['id' => $ownerMembershipId]);

        // 200: xoá staff bình thường, body chỉ có message.
        $staffId = $this->postJson($this->adminUrl('admin/staff'), [
            'name' => 'Tạm',
            'email' => 'tam@example.test',
            'password' => 'secure-pass-123',
        ])->json('data.id');

        $this->deleteJson($this->adminUrl('admin/staff/'.$staffId))
            ->assertOk()
            ->assertExactJson(['message' => 'Member removed from this store.']);
    }

    public function test_staff_cannot_manage_members(): void
    {
        $this->actingAsTenantRole('staff');

        $this->getJson($this->adminUrl('admin/staff'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/staff'), [
            'name' => 'X',
            'email' => 'x@example.test',
            'password' => 'secure-pass-123',
        ])->assertForbidden();
    }
}
