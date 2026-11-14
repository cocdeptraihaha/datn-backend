<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use App\Models\Order;
use Tests\TenantApiTestCase;

class OperationsApiTest extends TenantApiTestCase
{
    public function test_owner_can_create_discount_and_invalid_dates_are_rejected(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $this->postJson($this->tenantUrl($domain, 'admin/discounts'), [
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => 10,
            'start_date' => '2026-11-20',
            'end_date' => '2026-11-19',
        ])->assertUnprocessable()->assertJsonValidationErrors('end_date');

        $this->postJson($this->tenantUrl($domain, 'admin/discounts'), [
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => 10,
            'usage_limit' => 50,
        ])->assertCreated()->assertJsonPath('code', 'SAVE10');
    }

    public function test_staff_cannot_manage_discounts_or_read_invoices(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');

        $this->getJson($this->tenantUrl($domain, 'admin/discounts'))->assertForbidden();
        $this->getJson($this->tenantUrl($domain, 'admin/invoices'))->assertForbidden();
        $this->postJson($this->tenantUrl($domain, 'admin/discounts'), [
            'code' => 'STAFF10',
            'type' => 'percentage',
            'value' => 10,
        ])->assertForbidden();
    }

    public function test_owner_can_issue_invoice_and_staff_can_view_notification_logs(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-INV-001');

        $this->postJson($this->tenantUrl($domain, 'admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'INV-001',
            'total_amount' => 100,
            'vat_amount' => 8,
        ])->assertCreated()->assertJsonPath('invoice_number', 'INV-001');

        NotificationLog::create([
            'type' => 'email',
            'recipient' => 'customer@example.test',
            'status' => 'sent',
            'payload' => ['event' => 'order.created'],
        ]);
        $this->getJson($this->tenantUrl($domain, 'admin/notifications'))
            ->assertOk()->assertJsonFragment(['recipient' => 'customer@example.test']);
    }

    public function test_return_request_updates_order_and_validates_status(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = $this->createOrder('ORD-RET-001');

        $this->postJson($this->tenantUrl($domain, 'admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Damaged item',
            'status' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->postJson($this->tenantUrl($domain, 'admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Damaged item',
            'status' => 'pending',
        ])->assertCreated();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'fulfillment_status' => 'returned',
        ]);
    }

    private function createOrder(string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Operations Test',
            'customer_phone' => '0900000004',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
    }
}
