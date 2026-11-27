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

    public function test_store_returns_the_invoice_in_data_without_a_message(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-101');

        $response = $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-101',
            'total_amount' => 100,
            'vat_amount' => 8,
        ])->assertCreated();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertJsonKeys($response, self::INVOICE_KEYS);
        // `Invoice::create()` không đọc lại DB: field không gửi lên vẫn null dù
        // schema có default. Hành vi cũ, Resource giữ nguyên.
        $response->assertJsonPath('data.status', null);
    }

    public function test_show_returns_a_single_invoice(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-102');

        $id = $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-102',
            'total_amount' => 100,
        ])->json('data.id');

        $response = $this->getJson($this->adminUrl("admin/invoices/{$id}"))->assertOk();

        $this->assertJsonKeys($response, self::INVOICE_KEYS);
        $response->assertJsonPath('data.invoice_number', 'INV-102');
    }

    public function test_duplicate_invoice_number_is_rejected(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-103');

        $payload = [
            'order_id' => $order->id,
            'invoice_number' => 'INV-DUP',
            'total_amount' => 100,
        ];

        $this->postJson($this->adminUrl('admin/invoices'), $payload)->assertCreated();
        $this->postJson($this->adminUrl('admin/invoices'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_number']);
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
