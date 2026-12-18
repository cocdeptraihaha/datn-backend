<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class DashboardContractTest extends TenantApiTestCase
{
    use AssertsJsonShape, CreatesOrderFixtures;

    public function test_dashboard_exposes_every_group_the_admin_ui_reads(): void
    {
        $this->actingAsTenantRole('owner');

        $this->makeOrder('ORD-DASH-1');
        $this->makeOrder('ORD-DASH-2', ['status' => 'cancelled']);
        Customer::create(['name' => 'Khách', 'phone' => '0900000009']);

        $body = $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->json();

        $this->assertSame(
            [],
            array_values(array_diff(['kpis', 'revenue_trend', 'customer_trend', 'status_counts', 'recent_orders', 'top_products', 'tenant'], array_keys($body))),
            'Dashboard thiếu nhóm dữ liệu mà admin UI đọc.',
        );

        $this->assertSame(
            ['total_revenue', 'total_orders', 'total_customers', 'low_stock_items'],
            array_keys($body['kpis']),
        );

        $this->assertSame(2, $body['status_counts']['open'] + $body['status_counts']['cancelled']);
        $this->assertSame(1, $body['status_counts']['cancelled']);

        $this->assertNotEmpty($body['recent_orders']);
        $this->assertSame(
            ['id', 'order_number', 'customer_name', 'payment_method', 'grand_total', 'status', 'created_at'],
            array_keys($body['recent_orders'][0]),
        );
    }
}
