<?php

namespace Tests\Feature\Contract;

use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class DiscountContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const DISCOUNT_KEYS = [
        'id',
        'code',
        'type',
        'value',
        'min_requirement',
        'usage_limit',
        'start_date',
        'end_date',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public function test_index_returns_a_data_list(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => 10,
        ])->assertCreated();

        $response = $this->getJson($this->adminUrl('admin/discounts'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, self::DISCOUNT_KEYS);
    }

    public function test_store_returns_the_discount_in_data_without_a_message(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'SAVE20',
            'type' => 'fixed',
            'value' => 25000,
            'usage_limit' => 5,
        ])->assertCreated();

        // Bản gốc không có `message`; chỉ đổi ruột sang Resource.
        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertJsonKeys($response, self::DISCOUNT_KEYS);
        $response->assertJsonPath('data.code', 'SAVE20');
        // Model không khai báo cast decimal nên giá trị đi nguyên như DB trả.
        $response->assertJsonPath('data.value', 25000);
    }

    public function test_show_returns_a_single_discount(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'ONE',
            'type' => 'percentage',
            'value' => 5,
        ])->json('data.id');

        $response = $this->getJson($this->adminUrl("admin/discounts/{$id}"))->assertOk();

        $this->assertJsonKeys($response, self::DISCOUNT_KEYS);
        $response->assertJsonPath('data.id', $id);
    }

    public function test_update_returns_the_updated_discount(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'UPD',
            'type' => 'percentage',
            'value' => 5,
        ])->json('data.id');

        $response = $this->putJson($this->adminUrl("admin/discounts/{$id}"), [
            'value' => 15,
        ])->assertOk();

        $response->assertJsonPath('data.value', 15);
        $response->assertJsonPath('data.code', 'UPD');
    }

    public function test_destroy_returns_204_with_a_null_body(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'DEL',
            'type' => 'percentage',
            'value' => 5,
        ])->json('data.id');

        $this->deleteJson($this->adminUrl("admin/discounts/{$id}"))->assertNoContent();

        $this->getJson($this->adminUrl('admin/discounts'))->assertJsonCount(0, 'data');
    }

    public function test_end_date_must_not_precede_start_date(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'BAD',
            'type' => 'percentage',
            'value' => 5,
            'start_date' => '2026-11-20',
            'end_date' => '2026-11-19',
        ])->assertUnprocessable()->assertJsonValidationErrors(['end_date']);
    }

    public function test_update_ignores_the_discount_own_code(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'KEEP',
            'type' => 'percentage',
            'value' => 5,
        ])->json('data.id');

        // Giữ nguyên code của chính nó thì phải qua (Rule::unique()->ignore()).
        $this->putJson($this->adminUrl("admin/discounts/{$id}"), ['code' => 'KEEP'])->assertOk();
    }

    public function test_staff_role_cannot_manage_discounts(): void
    {
        // `discounts.manage` không nằm trong quyền của staff (config/tenant_permissions.php).
        $this->actingAsTenantRole('staff');

        $this->getJson($this->adminUrl('admin/discounts'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/discounts'), [
            'code' => 'STAFF10',
            'type' => 'percentage',
            'value' => 10,
        ])->assertForbidden();
    }
}
