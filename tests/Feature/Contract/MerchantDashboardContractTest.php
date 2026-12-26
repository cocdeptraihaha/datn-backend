<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use Tests\TenantApiTestCase;

class MerchantDashboardContractTest extends TenantApiTestCase
{
    public function test_dashboard_separates_current_actions_from_vietnam_period_and_matches_chart_totals(): void
    {
        $this->actingAsTenantRole('owner');
        // 17:00 UTC is midnight in Viet Nam on the following calendar day.
        $old = $this->order('OLD', 'open', '2026-12-09 16:59:59', '900.00');
        $first = $this->order('FIRST', 'open', '2026-12-09 17:00:00', '100.00');
        $cancelled = $this->order('CANCELLED', 'cancelled', '2026-12-10 01:00:00', '90.00');
        $last = $this->order('LAST', 'confirmed', '2026-12-10 16:59:59', '200.00');
        $next = $this->order('NEXT', 'open', '2026-12-10 17:00:00', '500.00');

        $first->items()->create(['product_name' => 'Valid', 'sku' => 'GOOD', 'price' => '100.00', 'quantity' => 1, 'total' => '100.00']);
        $cancelled->items()->create(['product_name' => 'Cancelled', 'sku' => 'BAD', 'price' => '30.00', 'quantity' => 3, 'total' => '90.00']);

        foreach (['open', 'resolved'] as $status) {
            PaymentReconciliation::create(['source' => 'bank_hub_ipn', 'issue' => 'duplicate', 'transaction_id' => 'TEST-'.$status, 'status' => $status]);
        }

        $last->forceFill(['cod_collected_at' => '2026-12-10 06:00:00', 'cod_collected_dong' => 200, 'cod_remitted_at' => '2026-12-10 08:00:00', 'cod_remitted_dong' => 200])->save();
        $first->forceFill(['cod_collected_at' => '2026-12-10 06:00:00', 'cod_collected_dong' => 100])->save();

        foreach ([false, true] as $sandbox) {
            PaymentEvent::create([
                'order_id' => $old->id,
                'event_type' => PaymentEvent::BANK_IPN_MATCHED,
                'actor_type' => 'system',
                'amount_dong' => $sandbox ? 9000 : 300,
                'is_sandbox' => $sandbox,
                'occurred_at' => '2026-12-10 08:00:00',
            ]);
        }

        $data = $this->getJson($this->adminUrl('admin/dashboard?from=2026-12-10&to=2026-12-10&group_by=day'))->assertOk()
            ->assertJsonPath('range.from', '2026-12-10')
            ->assertJsonPath('range.previous_from', '2026-12-09')
            ->assertJsonPath('action_counts.open_orders', 3)
            ->assertJsonPath('action_counts.open_reconciliations', 1)
            ->assertJsonPath('kpis.total_orders.value', 3)
            ->assertJsonPath('kpis.total_orders.previous_value', 1)
            ->assertJsonPath('kpis.total_orders.change', 200)
            ->assertJsonPath('kpis.total_revenue.value', 300)
            ->assertJsonPath('kpis.total_receipts.value', 500)
            ->assertJsonPath('kpis.total_receipts.change', null)
            ->assertJsonPath('measures.sandbox_received_dong', 9000)
            ->assertJsonPath('measures.cod_pending_remittance_dong', 100)
            ->assertJsonPath('revenue_trend.0.orders', 3)
            ->assertJsonPath('revenue_trend.0.revenue', 300)
            ->assertJsonPath('status_counts.open', 1)
            ->assertJsonPath('status_counts.cancelled', 1)
            ->assertJsonPath('top_products.0.product_name', 'Valid')
            ->assertJsonCount(1, 'top_products')
            ->assertJsonPath('recent_orders.0.id', $next->id)
            ->assertJsonPath('recent_orders.4.id', $old->id)
            ->json();

        $this->assertEquals($data['kpis']['total_orders']['value'], array_sum($data['status_counts']));
        $this->assertNotEmpty($data['generated_at']);

        $otherPeriod = $this->getJson($this->adminUrl('admin/dashboard?from=2026-12-08&to=2026-12-08'))->assertOk()
            ->assertJsonPath('action_counts.open_orders', 3)
            ->assertJsonPath('kpis.total_orders.value', 0)
            ->assertJsonPath('kpis.total_orders.change', null)
            ->assertJsonPath('recent_orders.0.id', $next->id);
        $this->assertSame($data['action_counts'], $otherPeriod->json('action_counts'));
    }

    public function test_previous_zero_is_not_a_hundred_percent_increase(): void
    {
        $this->actingAsTenantRole('owner');
        $this->order('NEW', 'open', '2026-12-15 05:00:00', '100.00');
        $customer = Customer::create(['name' => 'New customer', 'email' => 'new@example.test']);
        $customer->forceFill(['created_at' => '2026-12-15 05:00:00'])->save();

        $this->getJson($this->adminUrl('admin/dashboard?from=2026-12-15&to=2026-12-15'))->assertOk()
            ->assertJsonPath('kpis.total_orders.value', 1)
            ->assertJsonPath('kpis.total_orders.previous_value', 0)
            ->assertJsonPath('kpis.total_orders.change', null)
            ->assertJsonPath('kpis.total_revenue.previous_value', 0)
            ->assertJsonPath('kpis.total_revenue.change', null)
            ->assertJsonPath('kpis.total_customers.value', 1)
            ->assertJsonPath('kpis.total_customers.previous_value', 0)
            ->assertJsonPath('kpis.total_customers.change', null)
            ->assertJsonPath('customer_trend.0.total', 1);
    }

    private function order(string $number, string $status, string $createdAt, string $value): Order
    {
        $order = Order::create([
            'order_number' => $number, 'customer_name' => 'Test', 'customer_phone' => '0900000009',
            'status' => $status, 'payment_method' => 'cod', 'subtotal' => $value, 'grand_total' => $value,
            'shipping_address' => ['address' => 'Test'],
        ]);
        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }
}
