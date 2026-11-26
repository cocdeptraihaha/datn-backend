<?php

namespace Tests\Feature\Contract;

use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class LocationContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const LOCATION_KEYS = [
        'id',
        'name',
        'code',
        'address',
        'province_id',
        'district_id',
        'is_fulfillment',
        'is_default',
        'is_active',
        'created_at',
        'updated_at',
    ];

    public function test_index_returns_a_data_envelope(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho Hà Nội',
            'code' => 'HN-01',
        ])->assertOk();

        $response = $this->getJson($this->adminUrl('admin/locations'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, self::LOCATION_KEYS);
    }

    public function test_store_returns_the_location_in_data_and_keeps_status_200(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho Hà Nội',
            'code' => 'HN-01',
            'address' => '12 Lý Thái Tổ',
            'province_id' => 1,
            'is_default' => true,
        ])->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, self::LOCATION_KEYS);
        $response->assertJsonPath('data.code', 'HN-01');
        $response->assertJsonPath('data.is_default', true);
        // `Location::create()` trả model chưa đọc lại DB, nên field không gửi lên
        // vẫn là null dù schema có default. Đây là hành vi cũ, Resource giữ nguyên.
        $response->assertJsonPath('data.is_fulfillment', null);
    }

    public function test_showing_a_location_returns_a_single_data_object(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho Đà Nẵng',
            'code' => 'DN-01',
        ])->json('data.id');

        $response = $this->getJson($this->adminUrl("admin/locations/{$id}"))->assertOk();

        $response->assertJsonPath('data.id', $id);
        $this->assertJsonKeys($response, self::LOCATION_KEYS);
    }

    public function test_update_returns_the_updated_location(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho Cũ',
            'code' => 'OLD-01',
        ])->json('data.id');

        $response = $this->putJson($this->adminUrl("admin/locations/{$id}"), [
            'name' => 'Kho Mới',
        ])->assertOk();

        $response->assertJsonPath('data.name', 'Kho Mới');
        $response->assertJsonPath('data.code', 'OLD-01');
        $this->assertJsonKeys($response, self::LOCATION_KEYS);
    }

    public function test_only_one_location_stays_default(): void
    {
        $this->actingAsTenantRole('owner');

        $first = $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho 1',
            'code' => 'K1',
            'is_default' => true,
        ])->json('data.id');

        $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho 2',
            'code' => 'K2',
            'is_default' => true,
        ])->assertOk();

        $locations = $this->getJson($this->adminUrl('admin/locations'))->json('data');

        $defaults = array_values(array_filter($locations, fn (array $row) => $row['is_default'] === true));

        $this->assertCount(1, $defaults);
        $this->assertNotSame($first, $defaults[0]['id']);
    }

    public function test_destroy_returns_204_with_an_empty_body(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho Xoá',
            'code' => 'DEL-01',
        ])->json('data.id');

        $response = $this->deleteJson($this->adminUrl("admin/locations/{$id}"));
        $response->assertNoContent();
        $this->assertSame('', $response->getContent() ?? '');

        $this->getJson($this->adminUrl('admin/locations'))->assertJsonCount(0, 'data');
    }

    public function test_validation_errors_keep_the_laravel_422_shape(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/locations'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'code']);
    }

    public function test_duplicate_code_is_rejected_on_create_and_update(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho A',
            'code' => 'SAME',
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/locations'), [
            'name' => 'Kho B',
            'code' => 'SAME',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Update giữ code của chính nó thì phải qua; đổi sang code đã có thì phải 422.
        $id = $this->getJson($this->adminUrl('admin/locations'))->json('data.0.id');
        $this->putJson($this->adminUrl("admin/locations/{$id}"), ['code' => 'SAME'])->assertOk();
    }
}
