<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminBillingSearchTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'http://platform.localhost/api/superadmin';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
    }

    private function tenant(string $id, string $storeName, string $status = 'active'): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => $status,
            'store_name' => $storeName,
        ]));
    }

    private function subscription(Tenant $tenant, Plan $plan, string $status = 'active'): Subscription
    {
        return Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => User::factory()->create()->id,
            'plan_id' => $plan->id,
            'status' => $status,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    private function invoice(Tenant $tenant, string $number, string $status = 'paid'): PlatformInvoice
    {
        return PlatformInvoice::create([
            'tenant_id' => $tenant->id,
            'invoice_number' => $number,
            'amount' => 100000,
            'status' => $status,
        ]);
    }

    public function test_subscription_search_matches_tenant_store_and_plan_case_insensitively(): void
    {
        $alpha = $this->tenant('shop-alpha-01', 'Bakery Alpha');
        $beta = $this->tenant('shop-beta-02', 'Coffee Beta');
        $gamma = $this->tenant('shop-gamma-03', 'Morning Bakery');
        $pool = $this->tenant('pool-hidden-04', 'Bakery Pool', 'pool');
        $pro = Plan::create(['name' => 'Pro Plan', 'slug' => 'pro-search', 'price' => 100000, 'interval' => 'month']);
        $starter = Plan::create(['name' => 'Starter Plan', 'slug' => 'starter-search', 'price' => 50000, 'interval' => 'month']);

        $alphaSub = $this->subscription($alpha, $pro);
        $betaSub = $this->subscription($beta, $starter, 'cancelled');
        $gammaSub = $this->subscription($gamma, $starter);
        $this->subscription($pool, $pro);

        $default = $this->getJson(self::BASE.'/subscriptions')->assertOk();
        $default->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 15);

        $this->getJson(self::BASE.'/subscriptions?search=ALPHA-01')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alphaSub->id);

        $this->getJson(self::BASE.'/subscriptions?search=bAkErY')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $alphaSub->id])
            ->assertJsonFragment(['id' => $gammaSub->id]);

        $this->getJson(self::BASE.'/subscriptions?search=PRO%20PLAN')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alphaSub->id);

        $this->getJson(self::BASE.'/subscriptions?search=beta&status=cancelled&per_page=10')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $betaSub->id)
            ->assertJsonPath('meta.per_page', 10);

        $this->getJson(self::BASE.'/subscriptions?search=bakery&status=cancelled')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->getJson(self::BASE.'/subscriptions?search=bakery&tenant_id='.$beta->id)
            ->assertOk()->assertJsonCount(0, 'data');

        $this->getJson(self::BASE.'/subscriptions?search=')
            ->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_platform_invoice_search_matches_tenant_store_and_invoice_number_case_insensitively(): void
    {
        $alpha = $this->tenant('invoice-alpha-01', 'Bakery Alpha');
        $beta = $this->tenant('invoice-beta-02', 'Coffee Beta');

        $this->invoice($alpha, 'INV-ALPHA-2026-001');
        $betaInvoice = $this->invoice($beta, 'INV-BETA-2026-002', 'pending');
        $this->invoice($alpha, 'INV-OTHER-2026-003');

        $default = $this->getJson(self::BASE.'/invoices')->assertOk();
        $default->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 15);

        $this->getJson(self::BASE.'/invoices?search=ALPHA-01')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->getJson(self::BASE.'/invoices?search=bAkErY')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->getJson(self::BASE.'/invoices?search=inv-beta-2026')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $betaInvoice->id);

        $this->getJson(self::BASE.'/invoices?search=alpha&status=paid&per_page=10')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 10);

        $this->getJson(self::BASE.'/invoices?search=alpha&status=pending')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->getJson(self::BASE.'/invoices?search=bakery&tenant_id='.$beta->id)
            ->assertOk()->assertJsonCount(0, 'data');

        $this->getJson(self::BASE.'/invoices?search='.str_repeat('a', 256))
            ->assertUnprocessable();
    }
}
