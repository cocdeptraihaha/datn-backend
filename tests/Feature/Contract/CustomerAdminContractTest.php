<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use App\Models\Order;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class CustomerAdminContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const CUSTOMER_KEYS = [
        'id',
        'customer_account_id',
        'name',
        'email',
        'phone',
        'gender',
        'default_address',
        'loyalty_points',
        'created_at',
        'updated_at',
    ];

    public function test_index_keeps_data_meta_and_moves_summary_into_meta(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('An');
        $this->makeOrder($customer, 'ORD-C-1', 150000);

        $response = $this->getJson($this->adminUrl('admin/customers'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'summary']);
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('meta.summary.total_customers', 1);
        $response->assertJsonPath('meta.summary.buyers', 1);
        $response->assertJsonPath('meta.summary.total_spent', 150000);

        // Row = customer + 3 chỉ số mua hàng.
        $row = $response->json('data.0');
        foreach ([...self::CUSTOMER_KEYS, 'orders_count', 'total_spent', 'last_order_at'] as $key) {
            $this->assertArrayHasKey($key, $row, "row thiếu key [{$key}]");
        }
        $this->assertSame(1, $row['orders_count']);
        // Không bao giờ lộ password.
        $this->assertArrayNotHasKey('password', $row);
    }

    public function test_index_excludes_cancelled_orders_from_the_stats(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('Bình');
        $this->makeOrder($customer, 'ORD-C-2', 200000);
        $this->makeOrder($customer, 'ORD-C-3', 100000, 'cancelled');

        $row = $this->getJson($this->adminUrl('admin/customers'))->assertOk()->json('data.0');

        $this->assertSame(1, $row['orders_count']);
        $this->assertEquals(200000, $row['total_spent']);
    }

    public function test_index_supports_search_and_the_has_orders_filter(): void
    {
        $this->actingAsTenantRole('owner');
        $buyer = $this->makeCustomer('Người mua');
        $this->makeOrder($buyer, 'ORD-C-SEARCH', 100000);
        $this->makeCustomer('Không mua');

        // search khớp theo tên
        $this->getJson($this->adminUrl('admin/customers?search=Người mua'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $buyer->id);

        // has_orders=1 chỉ trả khách đã có đơn
        $this->getJson($this->adminUrl('admin/customers?has_orders=1'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $buyer->id);
    }

    public function test_show_returns_the_customer_with_stats_and_orders_in_meta(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('Chi');
        $this->makeOrder($customer, 'ORD-C-4', 100000);

        $response = $this->getJson($this->adminUrl('admin/customers/'.$customer->id))->assertOk();

        $this->assertEnvelope($response, ['orders']);
        $response->assertJsonPath('data.orders_count', 1);
        $response->assertJsonPath('data.total_spent', 100000);
        $response->assertJsonCount(1, 'meta.orders');
        $response->assertJsonPath('meta.orders.0.order_number', 'ORD-C-4');
    }

    public function test_update_loyalty_points_returns_the_customer_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('Dũng');

        $response = $this->postJson($this->adminUrl('admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 20,
            'type' => 'add',
        ])->assertOk();

        $response->assertJsonPath('message', 'Loyalty points updated successfully');
        $this->assertJsonKeys($response, self::CUSTOMER_KEYS);
        $response->assertJsonPath('data.loyalty_points', 20);
    }

    public function test_loyalty_points_never_go_below_zero(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('Em');

        $this->postJson($this->adminUrl('admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 999,
            'type' => 'subtract',
        ])->assertOk()->assertJsonPath('data.loyalty_points', 0);
    }

    public function test_loyalty_type_is_constrained(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = $this->makeCustomer('Phong');

        $this->postJson($this->adminUrl('admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 5,
            'type' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);
    }

    private function makeCustomer(string $name): Customer
    {
        return Customer::create([
            'name' => $name,
            'email' => strtolower($name).'-'.uniqid().'@example.test',
            'phone' => '0900'.random_int(100000, 999999),
        ]);
    }

    private function makeOrder(Customer $customer, string $number, float $amount, string $status = 'open'): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'status' => $status,
            'grand_total' => $amount,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
    }
}
