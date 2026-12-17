<?php

namespace Tests\Feature;

use App\Models\PaymentEvent;
use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class TenantMetricsAggregationTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);
    }

    public function test_scheduled_command_aggregates_shop_day_and_analytics_reads_without_tenant_schema_fanout(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'metrics-shop', 'status' => 'active', 'store_name' => 'Metrics Shop']));
        $day = '2026-12-10';

        $tenant->run(function () use ($day) {
            $base = [
                'customer_name' => 'Khách',
                'customer_phone' => '0900000000',
                'shipping_address' => json_encode(['address' => 'HN']),
                'payment_method' => 'cod',
                'subtotal' => 100,
                'updated_at' => $day.' 10:00:00',
            ];

            $settledOne = DB::table('orders')->insertGetId($base + [
                'order_number' => 'MET-1',
                'status' => 'confirmed',
                'grand_total' => 300000,
                'created_at' => $day.' 09:00:00',
            ]);
            $settledTwo = DB::table('orders')->insertGetId($base + [
                'order_number' => 'MET-2',
                'status' => 'completed',
                'grand_total' => 200000,
                'created_at' => $day.' 16:00:00',
            ]);
            DB::table('orders')->insert($base + [
                'order_number' => 'MET-CANCELLED',
                'status' => 'cancelled',
                'grand_total' => 999000,
                'created_at' => $day.' 11:00:00',
            ]);
            DB::table('orders')->insert($base + [
                'order_number' => 'MET-OPEN',
                'status' => 'open',
                'grand_total' => 100000,
                'created_at' => $day.' 12:00:00',
            ]);
            DB::table('orders')->insert($base + [
                'order_number' => 'MET-NEXT-DAY',
                'status' => 'confirmed',
                'grand_total' => 700000,
                'created_at' => '2026-12-11 00:10:00',
            ]);

            PaymentEvent::create([
                'order_id' => $settledOne,
                'event_type' => PaymentEvent::BANK_IPN_MATCHED,
                'actor_type' => 'system',
                'actor_id' => null,
                'amount_dong' => 300000,
                'is_sandbox' => true,
                'evidence_type' => 'bank_ipn',
                'evidence_reference' => 'tx-sandbox-1',
                'occurred_at' => $day.' 09:05:00',
            ]);
            // COD settlement on order 2 is not sandbox paid.
            PaymentEvent::create([
                'order_id' => $settledTwo,
                'event_type' => PaymentEvent::CUSTOMER_COLLECTED,
                'actor_type' => 'user',
                'actor_id' => 1,
                'amount_dong' => 50000,
                'is_sandbox' => false,
                'occurred_at' => $day.' 16:05:00',
            ]);
        });

        $this->artisan('metrics:aggregate-daily', ['--date' => $day])->assertSuccessful();

        $metric = TenantDailyMetric::query()->where('tenant_id', $tenant->id)->whereDate('metric_date', $day)->sole();
        $this->assertSame('ok', $metric->source_status);
        $this->assertSame(2, $metric->orders_count);
        $this->assertSame('500000.00', (string) $metric->gmv);
        $this->assertSame(1, $metric->sandbox_paid_orders);
        $this->assertSame('300000.00', (string) $metric->sandbox_paid_amount);
        $this->assertNotNull($metric->aggregated_at);

        // Chạy lại không tạo bản ghi trùng và giữ nguyên số liệu.
        $this->artisan('metrics:aggregate-daily', ['--date' => $day])->assertSuccessful();
        $this->assertSame(1, TenantDailyMetric::query()->where('tenant_id', $tenant->id)->count());

        // Analytics chỉ đọc bảng trung tâm: bỏ bảng tenant đi vẫn trả đúng số đã tổng hợp.
        Schema::dropIfExists('orders');
        Schema::dropIfExists('payment_events');

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->getJson("http://platform.localhost/api/superadmin/analytics?from={$day}&to={$day}")
            ->assertOk()
            ->assertJsonPath('data.kpis.commerce.available', true)
            ->assertJsonPath('data.kpis.commerce.partial', false)
            ->assertJsonPath('data.kpis.commerce.orders', 2)
            ->assertJsonPath('data.kpis.commerce.gmv', 500000)
            ->assertJsonPath('data.kpis.commerce.aov', 250000)
            ->assertJsonPath('data.kpis.commerce.sandbox_paid_orders', 1)
            ->assertJsonPath('data.kpis.commerce.sandbox_paid_amount', 300000)
            ->assertJsonPath('data.kpis.commerce.non_sandbox_gmv', 200000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.gmv', 500000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.sandbox_paid_amount', 300000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.non_sandbox_gmv', 200000);
    }
}
