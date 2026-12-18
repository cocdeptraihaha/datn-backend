<?php

namespace Tests\Feature\Contract;

use App\Models\Order;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class InvoiceContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const INVOICE_KEYS = [
        'id',
        'order_id',
        'invoice_number',
        'total_amount',
        'vat_amount',
        'status',
        'kind',
        'sandbox',
        'paid_amount',
        'outstanding_amount',
        'issued_at',
        'issued_by',
        'voided_at',
        'voided_by',
        'void_reason',
        'snapshot',
        'created_at',
        'updated_at',
    ];

    public function test_index_returns_a_paginated_data_envelope(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-100');

        $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-100',
            'total_amount' => 100,
        ])->assertCreated();

        $response = $this->getJson($this->adminUrl('admin/invoices'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, self::INVOICE_KEYS);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_store_derives_the_invoice_in_data_from_the_order(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-101');

        $response = $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-CLIENT-TAMPER',
            'total_amount' => 999999,
            'vat_amount' => 8,
            'status' => 'paid',
        ])->assertCreated();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertJsonKeys($response, self::INVOICE_KEYS);
        $response->assertJsonPath('data.status', 'issued');
        $response->assertJsonPath('data.kind', 'slip');
        $response->assertJsonPath('data.sandbox', false);
        $response->assertJsonPath('data.paid_amount', 0);
        $response->assertJsonPath('data.outstanding_amount', 100);
        $this->assertStringStartsWith('HD-', (string) $response->json('data.invoice_number'));
        $this->assertNotSame('INV-CLIENT-TAMPER', $response->json('data.invoice_number'));
        $this->assertEquals(100, (float) $response->json('data.total_amount'));
        $this->assertEquals(0, (float) $response->json('data.vat_amount'));
    }

    public function test_show_returns_a_single_invoice(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-102');

        $created = $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-102',
            'total_amount' => 100,
        ])->assertCreated();
        $id = $created->json('data.id');
        $number = $created->json('data.invoice_number');

        $response = $this->getJson($this->adminUrl("admin/invoices/{$id}"))->assertOk();

        $this->assertJsonKeys($response, self::INVOICE_KEYS);
        $response->assertJsonPath('data.invoice_number', $number);
    }

    public function test_repeating_store_for_the_same_order_is_idempotent(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-103');

        $payload = [
            'order_id' => $order->id,
            'invoice_number' => 'INV-DUP',
            'total_amount' => 100,
        ];

        $first = $this->postJson($this->adminUrl('admin/invoices'), $payload)->assertCreated();
        $second = $this->postJson($this->adminUrl('admin/invoices'), $payload)->assertOk();

        $second->assertJsonPath('data.id', $first->json('data.id'));
        $second->assertJsonPath('data.invoice_number', $first->json('data.invoice_number'));
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_staff_role_cannot_read_invoices(): void
    {
        // `invoices.view` không nằm trong quyền của staff.
        $this->actingAsTenantRole('staff');

        $this->getJson($this->adminUrl('admin/invoices'))->assertForbidden();
    }

    private function createOrder(string $orderNumber): Order
    {
        return Order::create([
            'order_number' => $orderNumber,
            'customer_name' => 'Khách lẻ',
            'customer_phone' => '0900000000',
            'shipping_address' => ['address' => '1 Trần Phú'],
            'grand_total' => 100,
        ]);
    }
}
