<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use App\Models\Order;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

/**
 * Khoá payload `/api/admin/dashboard`.
 *
 * Frontend đọc `kpis`, `revenue_trend`, `customer_trend`, `status_counts` và
 * `recent_orders` ở root; thiếu một key là chart/panel tương ứng rỗng.
 */
class DashboardContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    public function test_dashboard_exposes_every_group_the_admin_ui_reads(): void
    {
        $this->actingAsTenantRole('owner');

        $this->makeOrder('ORD-DASH-1');
        $this->makeOrder('ORD-DASH-2', 'cancelled');
        Customer::create(['name' => 'Khách', 'phone' => '0900000009']);

        $body = $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->json();

        // Dạng C cũ vẫn giữ payload phẳng, nhưng phải đủ 5 nhóm dữ liệu.
        $this->assertSame(
            [],
            array_values(array_diff(['kpis', 'revenue_trend', 'customer_trend', 'status_counts', 'recent_orders', 'top_products', 'tenant'], array_keys($body))),
            'Dashboard thiếu nhóm dữ liệu mà admin UI đọc.',
        );

        $this->assertSame(
            ['total_revenue', 'total_orders', 'total_customers', 'low_stock_items'],
            array_keys($body['kpis']),
        );

        // status_counts là số liệu toàn cửa hàng.
        $this->assertSame(2, $body['status_counts']['open'] + $body['status_counts']['cancelled']);
        $this->assertSame(1, $body['status_counts']['cancelled']);

        // recent_orders cùng shape mà bảng "Đơn hàng gần đây" render.
        $this->assertNotEmpty($body['recent_orders']);
        $this->assertSame(
            ['id', 'order_number', 'customer_name', 'payment_method', 'grand_total', 'status', 'created_at'],
            array_keys($body['recent_orders'][0]),
        );
    }

    private function makeOrder(string $number, string $status = 'open'): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => $status,
            'grand_total' => 100000,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }
}
