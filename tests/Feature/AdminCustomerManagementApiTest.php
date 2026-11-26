<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Tests\TenantApiTestCase;

class AdminCustomerManagementApiTest extends TenantApiTestCase
{
    private function makeCustomer(string $name, string $phone, ?string $email = null): Customer
    {
        return Customer::create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
        ]);
    }

    private function makeOrder(Customer $customer, string $number, string $status, float $total): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'status' => $status,
            'financial_status' => $status === 'completed' ? 'paid' : 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => $total,
            'discount_total' => 0,
            'shipping_total' => 0,
            'grand_total' => $total,
            'shipping_address' => ['address' => '123 Test'],
        ]);
    }

    public function test_customer_list_reports_purchase_stats_and_excludes_cancelled_orders(): void
    {
        $this->actingAsTenantRole('owner');

        $buyer = $this->makeCustomer('Loyal Buyer', '0900111001', 'buyer@example.test');
        $cancelledOnly = $this->makeCustomer('Cancelled Only', '0900111002');

        $this->makeOrder($buyer, 'ORD-1001', 'completed', 500000);
        $this->makeOrder($buyer, 'ORD-1002', 'open', 250000);
        $this->makeOrder($buyer, 'ORD-1003', 'cancelled', 999000);
        $this->makeOrder($cancelledOnly, 'ORD-1004', 'cancelled', 100000);

        $response = $this->getJson($this->adminUrl('admin/customers'))->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[$buyer->id]['orders_count']);
        $this->assertEquals(750000, $rows[$buyer->id]['total_spent']);
        $this->assertNotNull($rows[$buyer->id]['last_order_at']);

        $this->assertSame(0, $rows[$cancelledOnly->id]['orders_count']);
        $this->assertEquals(0, $rows[$cancelledOnly->id]['total_spent']);

        $this->assertEquals(2, $response->json('meta.summary.total_customers'));
        $this->assertEquals(1, $response->json('meta.summary.buyers'));
        $this->assertEquals(750000, $response->json('meta.summary.total_spent'));

        // Buyers are ordered before customers who never bought.
        $this->assertSame($buyer->id, $response->json('data.0.id'));
    }

    public function test_customer_list_supports_search_and_has_orders_filter(): void
    {
        $this->actingAsTenantRole('owner');

        $buyer = $this->makeCustomer('Nguyen Van Mua', '0900222001', 'mua@example.test');
        $this->makeCustomer('Tran Thi Chua', '0900222002', 'chua@example.test');
        $this->makeOrder($buyer, 'ORD-2001', 'completed', 120000);

        $searched = $this->getJson($this->adminUrl('admin/customers?search=mua@example.test'))
            ->assertOk();

        $this->assertCount(1, $searched->json('data'));
        $this->assertSame($buyer->id, $searched->json('data.0.id'));

        $buyersOnly = $this->getJson($this->adminUrl('admin/customers?has_orders=1'))
            ->assertOk();

        $this->assertCount(1, $buyersOnly->json('data'));
        $this->assertSame($buyer->id, $buyersOnly->json('data.0.id'));
    }

    public function test_customer_detail_returns_purchase_history_and_stats(): void
    {
        $this->actingAsTenantRole('owner');

        $buyer = $this->makeCustomer('History Buyer', '0900333001', 'history@example.test');
        $older = $this->makeOrder($buyer, 'ORD-3001', 'completed', 100000);
        $newer = $this->makeOrder($buyer, 'ORD-3002', 'open', 200000);
        $this->makeOrder($buyer, 'ORD-3003', 'cancelled', 300000);

        $older->forceFill(['created_at' => now()->subDays(2)])->save();
        $newer->forceFill(['created_at' => now()->subDay()])->save();

        // History includes cancelled orders, newest first.
        $this->getJson($this->adminUrl('admin/customers/'.$buyer->id))
            ->assertOk()
            ->assertJsonPath('data.orders_count', 2)
            ->assertJsonPath('data.total_spent', 300000)
            ->assertJsonCount(3, 'meta.orders')
            ->assertJsonPath('meta.orders.0.order_number', 'ORD-3003')
            ->assertJsonPath('meta.orders.1.order_number', 'ORD-3002')
            ->assertJsonPath('meta.orders.2.order_number', 'ORD-3001');
    }
}
