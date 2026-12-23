<?php

namespace Tests\Feature\Contract;

use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class AttributeContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const ATTRIBUTE_KEYS = [
        'id',
        'name',
        'code',
        'type',
        'values',
        'created_at',
        'updated_at',
    ];

    private const VALUE_KEYS = [
        'id',
        'attribute_id',
        'value',
        'label',
        'color_code',
        'products_count',
        'created_at',
        'updated_at',
    ];

    public function test_index_returns_a_data_list_of_attributes(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Kích cỡ',
            'code' => 'size',
            'type' => 'select',
        ])->assertCreated();

        $response = $this->getJson($this->adminUrl('admin/attributes'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, self::ATTRIBUTE_KEYS);
    }

    public function test_store_returns_the_attribute_inside_data(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Màu sắc',
            'code' => 'color',
            'type' => 'color',
        ])->assertCreated();

        $this->assertJsonKeys($response, self::ATTRIBUTE_KEYS);
        $response->assertJsonPath('message', 'Tạo thuộc tính thành công');
        $response->assertJsonPath('data.code', 'color');
        $response->assertJsonPath('data.values', []);
    }

    public function test_show_returns_a_single_attribute_with_its_values(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Dung lượng',
            'code' => 'storage',
            'type' => 'select',
        ])->json('data.id');

        $this->postJson($this->adminUrl("admin/attributes/{$id}/values"), [
            'value' => '256GB',
            'label' => 'Dung lượng 256',
        ])->assertCreated()->assertJsonPath('data.value', '256GB');

        $response = $this->getJson($this->adminUrl("admin/attributes/{$id}"))->assertOk();

        $this->assertJsonKeys($response, self::ATTRIBUTE_KEYS);
        $response->assertJsonCount(1, 'data.values');
        $this->assertSame(self::VALUE_KEYS, array_keys($response->json('data.values.0')));
    }

    public function test_update_returns_the_attribute_inside_data(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Cũ',
            'code' => 'old',
            'type' => 'text',
        ])->json('data.id');

        $response = $this->putJson($this->adminUrl("admin/attributes/{$id}"), [
            'name' => 'Mới',
        ])->assertOk();

        $response->assertJsonPath('message', 'Cập nhật thuộc tính thành công');
        $response->assertJsonPath('data.name', 'Mới');
        $response->assertJsonPath('data.code', 'old');
    }

    public function test_store_value_returns_attribute_value_inside_data(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Size',
            'code' => 'size',
            'type' => 'select',
        ])->json('data.id');

        $response = $this->postJson($this->adminUrl("admin/attributes/{$id}/values"), [
            'value' => 'XL',
        ])->assertCreated();

        $this->assertJsonKeys($response, self::VALUE_KEYS);
        $response->assertJsonPath('message', 'Thêm giá trị thuộc tính thành công');
        $response->assertJsonPath('data.attribute_id', $id);
    }

    public function test_update_value_returns_attribute_value_inside_data_with_products_count(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Màu sắc',
            'code' => 'color',
            'type' => 'color',
        ])->json('data.id');

        $valueId = $this->postJson($this->adminUrl("admin/attributes/{$id}/values"), [
            'value' => 'red',
        ])->assertCreated()->json('data.id');

        $response = $this->putJson($this->adminUrl("admin/attributes/values/{$valueId}"), [
            'value' => 'crimson',
            'label' => 'Đỏ thắm',
            'color_code' => '#DC143C',
        ])->assertOk();

        $this->assertJsonKeys($response, self::VALUE_KEYS);
        $response->assertJsonPath('message', 'Cập nhật giá trị thuộc tính thành công');
        $response->assertJsonPath('data.id', $valueId);
        $response->assertJsonPath('data.attribute_id', $id);
        $response->assertJsonPath('data.value', 'crimson');
        $response->assertJsonPath('data.label', 'Đỏ thắm');
        $response->assertJsonPath('data.color_code', '#DC143C');
        $response->assertJsonPath('data.products_count', 0);
    }

    public function test_destroy_endpoints_keep_the_message_only_body(): void
    {
        $this->actingAsTenantRole('owner');

        $id = $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'Tạm',
            'code' => 'temp',
            'type' => 'text',
        ])->json('data.id');

        $this->deleteJson($this->adminUrl("admin/attributes/{$id}"))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa thuộc tính thành công']);
    }

    public function test_validation_rejects_an_unknown_type(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/attributes'), [
            'name' => 'X',
            'code' => 'x',
            'type' => 'unknown',
        ])->assertStatus(422)->assertJsonValidationErrors(['type']);
    }
}
