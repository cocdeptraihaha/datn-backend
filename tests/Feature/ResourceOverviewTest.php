<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\QuotaService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class ResourceOverviewTest extends TenantApiTestCase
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

            public array $stubs = [];

            public function report(Tenant $tenant, bool $includeMonitoring = true): array
            {
                $this->calls[] = (string) $tenant->id;

                if (array_key_exists((string) $tenant->id, $this->stubs)) {
                    return $this->stubs[(string) $tenant->id];
                }

                return parent::report($tenant, $includeMonitoring);
            }
        };

        $this->app->instance(QuotaService::class, $this->quota);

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

    private function domain(string $tenantId, string $domain): TenantDomain
    {
        return TenantDomain::create([
            'tenant_id' => $tenantId,
            'domain' => $domain,
            'kind' => 'custom',
            'status' => 'verified',
            'ssl_status' => 'valid',
        ]);
    }

    private function report(array $overrides = []): array
    {
        return array_replace([
            'active' => true,
            'valid' => true,
            'usage' => ['products' => 0, 'staff' => 0, 'storage_mb' => 0],
            'limits' => ['products' => 10, 'staff' => 10, 'storage_mb' => 10],
            'plan_limits' => ['products' => 10, 'staff' => 10, 'storage_mb' => 10],
            'overrides' => [],
            'remaining' => ['products' => 10, 'staff' => 10, 'storage_mb' => 10],
            'exceeded' => [],
            'sources' => [],
        ], $overrides);
    }

    public function test_legacy_no_parameters_returns_all_assigned_tenants(): void
    {
        $this->tenant('shop-a', 'Alpha', 'active');
        $this->tenant('shop-b', 'Beta', 'suspended');
        $this->tenant('pool-c', 'Pool', 'pool');
        $this->quota->stubs = [
            'shop-a' => $this->report(),
            'shop-b' => $this->report(['active' => false]),
        ];

        $this->getJson(self::BASE.'/resources')
            ->assertOk()
            ->assertJsonCount(2, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 'shop-a')
            ->assertJsonPath('data.tenants.1.tenant.id', 'shop-b')
            ->assertJsonMissingPath('data.meta')
            ->assertJsonMissingPath('data.domains');

        $this->assertEqualsCanonicalizing(['shop-a', 'shop-b'], $this->quota->calls);
    }

    public function test_paginated_overview_measures_only_current_page_and_returns_page_domains(): void
    {
        $this->tenant('a-shop', 'Alpha');
        $this->tenant('b-shop', 'Beta');
        $this->tenant('c-shop', 'Gamma');
        $this->domain('a-shop', 'a.example.test');
        $this->domain('b-shop', 'b.example.test');
        $this->domain('c-shop', 'c.example.test');
        $this->quota->stubs = [
            'a-shop' => $this->report(),
            'b-shop' => $this->report(),
            'c-shop' => $this->report(),
        ];
        $this->quota->calls = [];

        $this->getJson(self::BASE.'/resources?page=2&per_page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.per_page', 2)
            ->assertJsonPath('data.meta.total', 3)
            ->assertJsonCount(1, 'data.domains')
            ->assertJsonPath('data.domains.0.domain', 'c.example.test')
            ->assertJsonPath('data.domains.0.tenant.id', 'c-shop')
            ->assertJsonPath('data.tenants.0.tenant.id', 'c-shop');

        $this->assertSame(['c-shop'], $this->quota->calls);
    }

    public function test_search_matches_tenant_id_store_name_and_authorized_domain(): void
    {
        $this->tenant('alpha-shop', 'Ngoc An');
        $this->tenant('beta-shop', 'Bakery Beta');
        $this->domain('beta-shop', 'beta-custom.example.test');
        $this->quota->stubs = [
            'alpha-shop' => $this->report(),
            'beta-shop' => $this->report(),
        ];

        $this->getJson(self::BASE.'/resources?search=ALPHA')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 'alpha-shop');

        $this->getJson(self::BASE.'/resources?search=ngoc')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 'alpha-shop');

        $this->getJson(self::BASE.'/resources?search=CUSTOM.EXAMPLE')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 'beta-shop');

        $this->getJson(self::BASE.'/resources?search=nomatch')
            ->assertOk()
            ->assertJsonCount(0, 'data.tenants')
            ->assertJsonPath('data.meta.total', 0);
    }

    public function test_domain_search_and_domain_payload_require_tenants_view(): void
    {
        config(['platform_rbac.roles.ops_only' => ['operations.view']]);
        $this->tenant('alpha-shop', 'Alpha');
        $this->domain('alpha-shop', 'alpha-domain.example.test');
        $this->quota->stubs = ['alpha-shop' => $this->report()];

        Sanctum::actingAs(User::factory()->create([
            'is_super_admin' => false,
            'platform_role' => 'ops_only',
        ]));

        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonMissingPath('data.domains');

        $this->getJson(self::BASE.'/resources?search=alpha-domain')
            ->assertOk()
            ->assertJsonCount(0, 'data.tenants')
            ->assertJsonPath('data.meta.total', 0);

        $this->getJson(self::BASE.'/resources?search=alpha-shop')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants');

        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->getJson(self::BASE.'/resources?per_page=10&refresh=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.domains')
            ->assertJsonPath('data.domains.0.domain', 'alpha-domain.example.test')
            ->assertJsonPath('data.domains.0.tenant_id', 'alpha-shop');
    }

    public function test_status_filter_matches_frontend_rules_before_pagination(): void
    {
        foreach (['t1-shop', 't2-shop', 't3-shop', 't4-shop', 't5-shop', 't6-shop'] as $id) {
            $this->tenant($id, 'Shop '.$id);
        }

        $this->quota->stubs = [
            't1-shop' => $this->report(),
            't2-shop' => $this->report(['exceeded' => ['max_products']]),
            't3-shop' => $this->report(['usage' => ['products' => 8, 'staff' => 0, 'storage_mb' => 0]]),
            't4-shop' => $this->report(['active' => false]),
            't5-shop' => $this->report(['limits' => ['products' => 10, 'staff' => 10]]),
            't6-shop' => $this->report(),
        ];
        $this->quota->calls = [];

        $this->getJson(self::BASE.'/resources?status=near')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 't3-shop')
            ->assertJsonPath('data.meta.total', 1);

        $this->assertCount(6, $this->quota->calls);

        $this->quota->calls = [];

        $this->getJson(self::BASE.'/resources?status=ok&page=2&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 't6-shop')
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.total', 2);

        $this->assertSame([], $this->quota->calls);

        $this->getJson(self::BASE.'/resources?status=over')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 't2-shop');

        $this->getJson(self::BASE.'/resources?status=invalid')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonPath('data.tenants.0.tenant.id', 't4-shop');

        $this->getJson(self::BASE.'/resources?status=unknown')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.tenants.0.tenant.id', 't5-shop');
    }

    public function test_paginated_reports_cache_for_five_minutes_and_refresh_replaces(): void
    {
        $this->travelTo(Carbon::parse('2026-12-26 10:00:00'));
        $this->tenant('a-shop', 'Alpha');
        $this->tenant('b-shop', 'Beta');
        $this->quota->stubs = [
            'a-shop' => $this->report(),
            'b-shop' => $this->report(),
        ];
        $this->quota->calls = [];

        $this->getJson(self::BASE.'/resources?search=a-shop&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.generated_at', '2026-12-26T10:00:00+00:00');
        $this->assertSame(['a-shop'], $this->quota->calls);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?search=a-shop&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.generated_at', '2026-12-26T10:00:00+00:00');
        $this->assertSame([], $this->quota->calls);

        $this->travel(2)->minutes();
        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?search=b-shop&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.generated_at', '2026-12-26T10:02:00+00:00');
        $this->assertSame(['b-shop'], $this->quota->calls);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonCount(2, 'data.tenants')
            ->assertJsonPath('data.generated_at', '2026-12-26T10:00:00+00:00');
        $this->assertSame([], $this->quota->calls);

        $this->travel(6)->minutes();
        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?search=a-shop&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.generated_at', '2026-12-26T10:08:00+00:00');
        $this->assertSame(['a-shop'], $this->quota->calls);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?search=a-shop&per_page=10&refresh=1')
            ->assertOk()
            ->assertJsonPath('data.generated_at', '2026-12-26T10:08:00+00:00');
        $this->assertSame(['a-shop'], $this->quota->calls);
    }

    public function test_limit_override_invalidates_cached_report(): void
    {
        $tenant = $this->tenant('limit-shop', 'Limit Shop');
        $this->domain('limit-shop', 'limit.example.test');
        $plan = Plan::create([
            'name' => 'Test Plan',
            'slug' => 'test-plan-overview',
            'price' => 100000,
            'interval' => 'month',
            'limits' => ['max_products' => 5, 'max_staff' => 5, 'max_storage_mb' => 5],
            'features' => [],
            'is_active' => true,
        ]);
        Subscription::create([
            'user_id' => User::factory()->create()->id,
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.active', true)
            ->assertJsonPath('data.tenants.0.report.limits.products', 5);
        $this->assertSame(['limit-shop'], $this->quota->calls);

        $this->quota->calls = [];
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.limits.products', 5);
        $this->assertSame([], $this->quota->calls);

        $this->putJson(self::BASE.'/tenants/limit-shop/limits', [
            'limits' => ['products' => 20],
            'reason' => 'test override',
        ])->assertOk()->assertJsonPath('data.limits.products', 20);

        $callsAfterOverride = count($this->quota->calls);
        $this->getJson(self::BASE.'/resources?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.limits.products', 20)
            ->assertJsonPath('data.tenants.0.report.overrides.products', 20);
        $this->assertSame($callsAfterOverride + 1, count($this->quota->calls));
    }

    public function test_overview_rejects_invalid_filters_and_pagination(): void
    {
        $this->getJson(self::BASE.'/resources?status=bogus')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->getJson(self::BASE.'/resources?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');

        $this->getJson(self::BASE.'/resources?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');
    }
}
