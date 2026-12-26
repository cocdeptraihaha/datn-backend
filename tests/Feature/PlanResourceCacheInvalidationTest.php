<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantResourceOverride;
use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\QuotaService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class PlanResourceCacheInvalidationTest extends TenantApiTestCase
{
    private const BASE = 'http://platform.localhost/api/superadmin';

    private object $quota;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);

        $this->quota = new class(app(AuditLogger::class)) extends QuotaService
        {
            public array $calls = [];

            public function report(Tenant $tenant, bool $includeMonitoring = true): array
            {
                $this->calls[] = (string) $tenant->id;

                return parent::report($tenant, $includeMonitoring);
            }
        };

        $this->app->instance(QuotaService::class, $this->quota);

        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
    }

    private function tenant(string $id): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => 'active',
            'store_name' => 'Shop '.$id,
        ]));
    }

    private function plan(string $slug, array $limits): Plan
    {
        return Plan::create([
            'name' => 'Plan '.$slug,
            'slug' => $slug,
            'price' => 100000,
            'interval' => 'month',
            'limits' => $limits,
            'features' => [],
            'is_active' => true,
        ]);
    }

    private function subscribe(Tenant $tenant, Plan $plan): Subscription
    {
        return Subscription::create([
            'user_id' => User::factory()->create()->id,
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    public function test_plan_update_invalidates_warm_cached_reports_only_for_affected_shops(): void
    {
        $planA = $this->plan('plan-a', ['max_products' => 5, 'max_staff' => 5, 'max_storage_mb' => 5]);
        $planB = $this->plan('plan-b', ['max_products' => 50, 'max_staff' => 50, 'max_storage_mb' => 50]);
        $shopA = $this->tenant('shop-a');
        $shopB = $this->tenant('shop-b');
        $shopC = $this->tenant('shop-c');
        $shopD = $this->tenant('shop-d');
        $this->subscribe($shopA, $planA);
        $this->subscribe($shopB, $planA);
        $this->subscribe($shopC, $planB);
        $this->subscribe($shopD, $planA);
        $this->subscribe($shopD, $planB);
        Cache::put('unrelated:cache-key', 'kept', 300);
        $this->quota->calls = [];

        $first = $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.limits.products', 5)
            ->assertJsonPath('data.tenants.2.report.limits.products', 50)
            ->assertJsonPath('data.tenants.3.report.limits.products', 50)
            ->json('data.generated_at');
        $this->assertEqualsCanonicalizing(['shop-a', 'shop-b', 'shop-c', 'shop-d'], $this->quota->calls);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.generated_at', $first);
        $this->assertSame([], $this->quota->calls, 'Warm cache must serve without measurement.');

        $this->putJson(self::BASE.'/plans/'.$planA->id, [
            'limits' => ['max_products' => 20, 'max_staff' => 30, 'max_storage_mb' => 40],
        ])->assertOk()->assertJsonPath('data.limits.max_products', 20);

        $this->assertSame('kept', Cache::get('unrelated:cache-key'));
        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.plan_limits.products', 20)
            ->assertJsonPath('data.tenants.0.report.limits.products', 20)
            ->assertJsonPath('data.tenants.0.report.plan_limits.storage_mb', 40)
            ->assertJsonPath('data.tenants.0.report.limits.storage_mb', 40)
            ->assertJsonPath('data.tenants.1.report.plan_limits.products', 20)
            ->assertJsonPath('data.tenants.2.report.limits.products', 50)
            ->assertJsonPath('data.tenants.3.report.limits.products', 50);

        $this->assertEqualsCanonicalizing(['shop-a', 'shop-b'], $this->quota->calls);
    }

    public function test_plan_update_preserves_tenant_overrides_when_invalidating_report(): void
    {
        $plan = $this->plan('plan-override', ['max_products' => 10, 'max_staff' => 10, 'max_storage_mb' => 10]);
        $tenant = $this->tenant('override-shop');
        $this->subscribe($tenant, $plan);
        $actor = User::factory()->create();
        TenantResourceOverride::create([
            'tenant_id' => $tenant->id,
            'limits' => ['products' => 3],
            'updated_by' => $actor->id,
            'reason' => 'test override',
        ]);
        $this->quota->calls = [];

        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.plan_limits.products', 10)
            ->assertJsonPath('data.tenants.0.report.overrides.products', 3)
            ->assertJsonPath('data.tenants.0.report.limits.products', 3);

        $this->putJson(self::BASE.'/plans/'.$plan->id, [
            'limits' => ['max_products' => 20, 'max_staff' => 25, 'max_storage_mb' => 30],
        ])->assertOk();

        $this->assertSame(['products' => 3], TenantResourceOverride::where('tenant_id', $tenant->id)->sole()->limits);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.plan_limits.products', 20)
            ->assertJsonPath('data.tenants.0.report.plan_limits.staff', 25)
            ->assertJsonPath('data.tenants.0.report.overrides.products', 3)
            ->assertJsonPath('data.tenants.0.report.limits.products', 3)
            ->assertJsonPath('data.tenants.0.report.limits.staff', 25);
        $this->assertSame(['override-shop'], $this->quota->calls);
    }
}
