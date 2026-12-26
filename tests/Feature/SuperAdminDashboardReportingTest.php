<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminDashboardReportingTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(string $id, string $date, string $status = 'active'): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => $status,
            'created_at' => $date,
        ]));
    }

    public function test_all_time_is_explicit_and_growth_and_kpi_share_the_same_assigned_tenants(): void
    {
        $this->travelTo(now()->parse('2026-12-26 06:00:00 UTC'));
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $old = $this->makeTenant('old-shop', '2020-02-01 18:00:00');
        $new = $this->makeTenant('new-shop', '2026-12-20 00:00:00', 'suspended');
        $this->makeTenant('unassigned-pool', '2018-01-01 00:00:00', 'available');
        $old->domains()->create(['domain' => 'old-shop.localhost', 'created_at' => '2019-12-31 18:00:00']);
        TenantDailyMetric::create([
            'tenant_id' => $new->id,
            'metric_date' => '2026-12-21',
            'orders_count' => 2,
            'gmv' => 500,
            'sandbox_paid_orders' => 1,
            'sandbox_paid_amount' => 100,
            'source_status' => 'ok',
        ]);

        $dashboard = 'http://platform.localhost/api/superadmin/dashboard';
        $default = $this->getJson($dashboard.'?extended=1')->assertOk()
            ->assertJsonPath('data.period.all_time', false)
            ->assertJsonPath('data.period.from', '2026-11-27')
            ->assertJsonPath('data.metrics.new_tenants_in_period', 1);

        $all = $this->getJson($dashboard.'?extended=1&all_time=1')->assertOk()
            ->assertJsonPath('data.period.all_time', true)
            ->assertJsonPath('data.period.from', '2020-01-01')
            ->assertJsonPath('data.period.to', '2026-12-26')
            ->assertJsonPath('data.metrics.total_tenants', 2)
            ->assertJsonPath('data.metrics.new_tenants_in_period', 2)
            ->assertJsonPath('data.growth_granularity', 'year')
            ->assertJsonPath('data.commerce.orders', 2)
            ->assertJsonPath('data.commerce.tenants_measured', 1)
            ->assertJsonPath('data.commerce.partial', true);
        $this->assertSame(2, array_sum(array_column($all->json('data.growth'), 'new_tenants')));
        $this->assertSame(1, array_sum(array_column($default->json('data.growth'), 'new_tenants')));
        $this->getJson('http://platform.localhost/api/superadmin/analytics?all_time=1')->assertOk()
            ->assertJsonPath('data.period.from', '2020-01-01')
            ->assertJsonPath('data.kpis.tenants.new_in_period', 2);
        $this->getJson($dashboard.'?from=2020-01-01&to=2020-01-05')->assertOk()
            ->assertJsonPath('data.metrics.new_tenants_in_period', 1)
            ->assertJsonPath('data.growth.0.date', '2020-01-01');
        $this->getJson($dashboard.'?from=2026-01-01&to=2026-12-26')->assertOk()
            ->assertJsonPath('data.growth_granularity', 'month')
            ->assertJsonPath('data.growth.0.label', '12/2026');
    }

    public function test_dashboard_receipts_stay_sandbox_and_empty_alerts_are_an_explicit_empty_list(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $tenant = $this->makeTenant('sandbox-shop', now()->subYear()->toDateTimeString());
        $plan = Plan::create(['name' => 'Test plan', 'slug' => 'dashboard-plan', 'price' => 1000, 'interval' => 'month', 'is_active' => true]);
        Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addMonth(),
        ]);
        foreach (['sandbox', 'production'] as $environment) {
            PlatformInvoice::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'invoice_number' => 'TEST-DASH-'.$environment,
                'amount' => 1000,
                'subtotal' => 1000,
                'refunded_amount' => 200,
                'currency' => 'VND',
                'environment' => $environment,
                'kind' => 'manual',
                'status' => 'paid',
                'paid_at' => now(),
            ]);
        }

        $data = $this->getJson('http://platform.localhost/api/superadmin/dashboard?extended=1')
            ->assertOk()
            ->assertJsonPath('data.saas_revenue.environment', 'sandbox')
            ->assertJsonPath('data.saas_revenue.paid_invoices', 1)
            ->assertJsonPath('data.alerts', [])
            ->json('data');

        $this->assertSame(800.0, (float) $data['saas_revenue']['collected_net_in_period']);
        $this->assertSame(1000.0, (float) $data['metrics']['mrr']);
        $this->assertSame(12000.0, (float) $data['metrics']['arr']);
        $this->assertSame(1000.0, (float) $data['plan_fees']['months'][5]['amount']);
    }
}
