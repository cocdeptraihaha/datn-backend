<?php

namespace Tests\Feature\Contract;

use App\Models\Fulfillment;
use App\Models\Order;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class FulfillmentContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const FULFILLMENT_KEYS = [
        'id',
        'order_id',
        'status',
        'tracking_number',
        'shipping_provider',
        'created_at',
        'updated_at',
    ];

    public function test_index_returns_a_paginated_envelope(): void
    {
        $this->actingAsTenantRole('owner');
        $this->makeFulfillment();

        $response = $this->getJson($this->adminUrl('admin/fulfillments'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, [...self::FULFILLMENT_KEYS, 'order']);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_show_returns_a_single_fulfillment_with_its_order(): void
    {
        $this->actingAsTenantRole('owner');
        $fulfillment = $this->makeFulfillment();

        $response = $this->getJson($this->adminUrl("admin/fulfillments/{$fulfillment->id}"))->assertOk();

        $this->assertJsonKeys($response, [...self::FULFILLMENT_KEYS, 'order']);
        $response->assertJsonPath('data.id', $fulfillment->id);
        $response->assertJsonPath('data.order.id', $fulfillment->order_id);
    }

    public function test_update_status_returns_the_fulfillment_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $fulfillment = $this->makeFulfillment();

        $response = $this->putJson($this->adminUrl("admin/fulfillments/{$fulfillment->id}/status"), [
            'status' => 'shipped',
            'tracking_number' => 'TRACK-999',
            'shipping_provider' => 'GHN',
        ])->assertOk();

        $this->assertJsonKeys($response, self::FULFILLMENT_KEYS);
        $response->assertJsonPath('data.status', 'shipped');
        $response->assertJsonPath('data.tracking_number', 'TRACK-999');
        $response->assertJsonPath('data.shipping_provider', 'GHN');
    }

    public function test_staff_role_can_update_a_fulfillment(): void
    {
        // Nhân viên có quyền `fulfillments.update_status` (config/tenant_permissions.php).
        $this->actingAsTenantRole('staff');
        $fulfillment = $this->makeFulfillment();

        $this->putJson($this->adminUrl("admin/fulfillments/{$fulfillment->id}/status"), [
            'status' => 'shipped',
            'tracking_number' => 'TRACK-STAFF',
            'shipping_provider' => 'GHN',
        ])->assertOk()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.tracking_number', 'TRACK-STAFF')
            ->assertJsonPath('data.shipping_provider', 'GHN');

        $fresh = $fulfillment->fresh();
        $this->assertSame('shipped', $fresh->status);
        $this->assertSame('TRACK-STAFF', $fresh->tracking_number);
        $this->assertSame('GHN', $fresh->shipping_provider);
    }

    public function test_status_is_required_and_the_tracking_fields_are_nullable(): void
    {
        $this->actingAsTenantRole('owner');
        $fulfillment = $this->makeFulfillment();

        $this->putJson($this->adminUrl("admin/fulfillments/{$fulfillment->id}/status"), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->putJson($this->adminUrl("admin/fulfillments/{$fulfillment->id}/status"), [
            'status' => 'packed',
        ])->assertOk()->assertJsonPath('data.tracking_number', null);
    }

    private function makeFulfillment(): Fulfillment
    {
        $order = Order::create([
            'order_number' => 'ORD-FUL-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Recipient',
            'customer_phone' => '0900000003',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);

        return Fulfillment::create(['order_id' => $order->id, 'status' => 'pending']);
    }
}
