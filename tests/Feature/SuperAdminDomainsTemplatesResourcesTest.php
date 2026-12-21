<?php

namespace Tests\Feature;

use App\Jobs\SeedTenantSitePages;
use App\Models\BankHubConnection;
use App\Models\FeatureFlag;
use App\Models\Plan;
use App\Models\Product;
use App\Models\PuckComponent;
use App\Models\PuckTemplate;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\Contracts\DnsLookup;
use App\Services\Platform\Contracts\SslProbe;
use App\Services\Platform\FeatureFlagService;
use App\Services\Platform\QuotaService;
use App\Services\Platform\TemplateService;
use App\Services\SitePage\SitePageService;
use Database\Factories\TenantFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class SuperAdminDomainsTemplatesResourcesTest extends TenantApiTestCase
{
    private object $dns;

    private object $ssl;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);

        $this->dns = new class implements DnsLookup
        {
            public array $records = [];

            public function txtRecords(string $name): array
            {
                return $this->records[$name] ?? [];
            }
        };
        $this->ssl = new class implements SslProbe
        {
            public array $result = ['valid' => true, 'error' => null];

            public function check(string $domain): array
            {
                return $this->result;
            }
        };

        $this->app->instance(DnsLookup::class, $this->dns);
        $this->app->instance(SslProbe::class, $this->ssl);
    }

    private function makeTenant(string $id, string $status = 'active'): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => $status]));
    }

    public function test_existing_custom_domain_verification_and_ssl_failure(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $a = $this->makeTenant('dom-a');
        Sanctum::actingAs($superadmin);

        $token = bin2hex(random_bytes(24));
        $domainId = TenantDomain::create([
            'tenant_id' => $a->id, 'domain' => 'shop.example.com', 'kind' => 'custom',
            'status' => 'pending', 'verification_token' => $token, 'ssl_status' => 'pending',
        ])->id;
        $this->assertDatabaseMissing('domains', ['domain' => 'shop.example.com']);
        $this->postJson("http://platform.localhost/api/superadmin/domains/{$domainId}/verify")
            ->assertStatus(409)->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseMissing('domains', ['domain' => 'shop.example.com']);

        $this->dns->records['_tenantify-verify.shop.example.com'] = [$token];
        $this->postJson("http://platform.localhost/api/superadmin/domains/{$domainId}/verify")
            ->assertOk()->assertJsonPath('data.status', 'verified');
        $this->assertDatabaseHas('domains', ['domain' => 'shop.example.com', 'tenant_id' => $a->id]);

        $this->ssl->result = ['valid' => false, 'error' => 'cert expired'];
        $this->postJson("http://platform.localhost/api/superadmin/domains/{$domainId}/check-ssl")
            ->assertOk()
            ->assertJsonPath('data.ssl_status', 'invalid')
            ->assertJsonPath('data.ssl_error', 'cert expired');
        $this->assertDatabaseHas('domains', ['domain' => 'shop.example.com', 'tenant_id' => $a->id]);
    }

    public function test_default_template_and_premium_component_entitlement(): void
    {
        $pageData = fn (string $title) => [
            'pages' => [[
                'slug' => 'home',
                'title' => $title,
                'page_type' => 'home',
                'data' => [
                    'content' => [['type' => 'HeroSection', 'props' => ['id' => 'h1', 'title' => $title]]],
                    'root' => ['props' => ['title' => $title]],
                ],
            ]],
        ];

        $template = PuckTemplate::create([
            'name' => 'Mẫu A',
            'slug' => 'mau-a',
            'industry' => 'fashion',
            'data' => $pageData('Mẫu A'),
            'status' => 'published',
            'is_default' => true,
        ]);
        $shop = $this->makeTenant('tpl-shop');
        $applied = app(TemplateService::class)->applyDefaultTemplate($shop);
        $this->assertTrue($applied);

        $template->update(['status' => 'hidden', 'is_default' => false]);
        $this->assertFalse(app(TemplateService::class)->applyDefaultTemplate($shop, true));
        $shop->run(function () {
            $this->assertSame('Mẫu A', SitePage::query()->where('slug', 'home')->value('published_title'));
        });

        PuckComponent::create(['key' => 'HeroSection', 'name' => 'HeroSection', 'is_enabled' => true, 'is_premium' => true]);
        $free = Plan::create(['name' => 'Free', 'slug' => 'free-test', 'price' => 0, 'interval' => 'month', 'features' => []]);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro-test', 'price' => 100000, 'interval' => 'month', 'features' => ['premium_components']]);
        $premiumShop = $this->makeTenant('premium-shop');
        $subscription = Subscription::create([
            'tenant_id' => $premiumShop->id,
            'plan_id' => $free->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $premiumShop->run(function () use ($pageData) {
            SitePage::create([
                'slug' => 'home-premium',
                'title' => 'Home',
                'page_type' => 'home',
                'draft_data' => $pageData('Gốc')['pages'][0]['data'],
                'published_data' => $pageData('Gốc')['pages'][0]['data'],
                'draft_version' => 1,
                'published_version' => 1,
                'published_at' => now(),
            ]);
        });

        tenancy()->initialize($premiumShop);
        $service = app(SitePageService::class);
        $page = $service->find('home-premium');

        $blocked = false;
        try {
            $service->saveDraft($page, $pageData('Premium')['pages'][0]['data'], 1);
        } catch (ValidationException) {
            $blocked = true;
        }
        $this->assertTrue($blocked);

        $subscription->forceFill(['plan_id' => $pro->id])->save();
        $service->saveDraft($page->fresh(), $pageData('Premium')['pages'][0]['data'], 1);
        $publishedBefore = $page->fresh()->published_data;

        $subscription->forceFill(['plan_id' => $free->id])->save();
        $blockedAfterDowngrade = false;
        try {
            $service->saveDraft($page->fresh(), $pageData('Premium 2')['pages'][0]['data'], 2);
        } catch (ValidationException) {
            $blockedAfterDowngrade = true;
        }
        $this->assertTrue($blockedAfterDowngrade);
        $this->assertSame($publishedBefore, $page->fresh()->published_data);
        tenancy()->end();
    }

    public function test_resource_quotas_overrides_feature_flag_priority_and_downgrade_keeps_data(): void
    {
        $plan = Plan::create([
            'name' => 'Quota',
            'slug' => 'quota-test',
            'price' => 0,
            'interval' => 'month',
            'limits' => ['max_products' => 1, 'max_staff' => 1, 'max_storage_mb' => 5, 'max_domains' => 1],
            'features' => [],
        ]);
        $tenant = $this->makeTenant('quota-shop');
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        Subscription::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        FeatureFlag::create(['key' => 'custom_domains', 'name' => 'Custom domains', 'default_enabled' => false, 'is_active' => true]);
        FeatureFlag::create(['key' => 'beta', 'name' => 'Beta', 'default_enabled' => false, 'is_active' => true]);

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $payload = fn (string $sku) => ['name' => 'SP '.$sku, 'base_price' => 1000, 'variants' => [['sku' => $sku, 'price' => 1000]]];
        $this->postJson($this->adminUrl('admin/products'), $payload('Q1'))->assertCreated();
        $this->postJson($this->adminUrl('admin/products'), $payload('Q2'))
            ->assertStatus(422)->assertJsonValidationErrors('products');

        $this->getJson($this->adminUrl('admin/feature-flags'))
            ->assertOk()
            ->assertJsonPath('data.flags.custom_domains', false)
            ->assertJsonPath('data.flags.beta', false);

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);

        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/limits", [
            'limits' => ['max_products' => 2],
            'reason' => 'Nâng tạm',
        ])->assertOk()->assertJsonPath('data.limits.products', 2);

        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/feature-flags", [
            'overrides' => ['beta' => true],
            'reason' => 'Bật beta cho shop thử',
        ])->assertOk();

        $flags = collect($this->getJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/feature-flags")->assertOk()->json('data.flags'))->keyBy('key');
        $this->assertTrue($flags['beta']['effective']);
        $this->assertFalse($flags['custom_domains']['effective']);

        $this->getJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/usage")
            ->assertOk()
            ->assertJsonPath('data.report.usage.products', 1)
            ->assertJsonPath('data.report.limits.products', 2);

        $plan->forceFill(['features' => ['custom_domains']])->save();
        $this->assertTrue(app(FeatureFlagService::class)->enabled('custom_domains', $tenant));

        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/feature-flags", [
            'overrides' => ['custom_domains' => false],
        ])->assertOk();
        $this->assertFalse(app(FeatureFlagService::class)->enabled('custom_domains', $tenant));

        Sanctum::actingAs($owner);
        $this->postJson($this->adminUrl('admin/products'), $payload('Q2'))->assertCreated();
        $this->getJson($this->adminUrl('admin/feature-flags'))
            ->assertOk()->assertJsonPath('data.flags.beta', true);

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/limits", [
            'limits' => ['max_products' => 1],
        ])->assertOk()->assertJsonPath('data.exceeded', ['products']);

        $tenant->run(function () {
            $this->assertSame(2, Product::query()->count());
        });

        $blocked = false;
        try {
            app(QuotaService::class)->assertWithin($tenant, 'storage_mb', 6);
        } catch (ValidationException) {
            $blocked = true;
        }
        $this->assertTrue($blocked);
    }

    public function test_payment_monitoring_reports_shop_state_without_exposing_secrets_or_bank_details(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $tenant = $this->makeTenant('paymon-shop');
        BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'account_xid' => Str::uuid()->toString(),
            'account_number' => '0123456789',
            'bank_name' => 'MBBank',
            'accounts_checked_at' => now(),
        ]);
        DB::table('payment_reconciliations')->insert([
            'source' => 'bank_hub_ipn',
            'issue' => 'underpaid',
            'transaction_id' => 'tx-secret-1',
            'expected_dong' => 10000,
            'received_dong' => 9000,
            'payload' => json_encode(['account_number' => '9999999999', 'secret' => 'top-secret']),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($superadmin);
        $response = $this->getJson("http://platform.localhost/api/superadmin/payment-monitoring/{$tenant->id}")
            ->assertOk()
            ->assertJsonPath('data.connection.connected', true)
            ->assertJsonPath('data.connection.account_last_four', '6789')
            ->assertJsonPath('data.stats.reconciliations_open', 1);

        $body = json_encode($response->json());
        $this->assertStringNotContainsString('0123456789', $body);
        $this->assertStringNotContainsString('9999999999', $body);
        $this->assertStringNotContainsString('top-secret', $body);
        $this->assertStringNotContainsString('account_xid', $body);

        $this->getJson('http://platform.localhost/api/superadmin/payment-monitoring')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.available', true);
    }

    public function test_quotas_are_enforced_on_real_writes_for_staff_and_media(): void
    {
        Mail::fake();
        $plan = Plan::create([
            'name' => 'Quota Writes',
            'slug' => 'quota-writes',
            'price' => 0,
            'interval' => 'month',
            'limits' => ['max_products' => 5, 'max_staff' => 1, 'max_storage_mb' => 5, 'max_domains' => 1],
            'features' => [],
        ]);
        $tenant = $this->makeTenant('quota-writes-shop');
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        Subscription::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        FeatureFlag::create(['key' => 'custom_domains', 'name' => 'Custom domains', 'default_enabled' => false, 'is_active' => true]);

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Nhân viên 1',
            'email' => 'staff1@example.test',
            'groups' => ['orders'],
        ])->assertCreated();
        $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Nhân viên 2',
            'email' => 'staff2@example.test',
            'groups' => ['orders'],
        ])->assertStatus(422)->assertJsonValidationErrors('staff');

        $bigFile = UploadedFile::fake()->create('big.jpg', 6 * 1024, 'image/jpeg');
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->post($this->adminUrl('admin/media'), ['file' => $bigFile], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('storage_mb');

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/feature-flags", [
            'overrides' => ['custom_domains' => true],
        ])->assertOk();

        $this->getJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/usage")
            ->assertOk()
            ->assertJsonPath('data.report.sources.database_mb', 'estimate')
            ->assertJsonPath('data.report.database_mb_is_estimate', true);
        $this->getJson('http://platform.localhost/api/superadmin/resources')
            ->assertOk()
            ->assertJsonPath('data.tenants.0.report.sources.database_mb', 'estimate');

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($this->adminUrl('admin/feature-flags'))
            ->assertOk()
            ->assertJsonPath('data.flags.custom_domains', true);
    }

    public function test_required_plan_is_enforced_when_applying_default_template(): void
    {
        $free = Plan::create(['name' => 'Free', 'slug' => 'free-tpl', 'price' => 0, 'interval' => 'month', 'is_active' => true]);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro-tpl', 'price' => 200000, 'interval' => 'month', 'is_active' => true]);
        PuckComponent::updateOrCreate(
            ['key' => 'HeroSection'],
            ['name' => 'HeroSection', 'is_enabled' => true, 'is_premium' => true, 'required_plan_id' => $pro->id],
        );
        $pageData = fn (string $title) => [
            'pages' => [[
                'slug' => 'home',
                'title' => $title,
                'page_type' => 'home',
                'data' => [
                    'content' => [['type' => 'HeroSection', 'props' => ['id' => 'h1', 'title' => $title]]],
                    'root' => ['props' => ['title' => $title]],
                ],
            ]],
        ];

        $template = PuckTemplate::create([
            'name' => 'Mẫu Pro',
            'slug' => 'mau-pro',
            'required_plan_id' => $pro->id,
            'data' => $pageData('Mẫu Pro'),
            'status' => 'published',
            'is_default' => true,
        ]);

        $tenant = $this->makeTenant('tpl-plan-shop');
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $free->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $tenant->run(function () use ($pageData) {
            SitePage::create([
                'slug' => 'home',
                'title' => 'Giữ nguyên',
                'published_title' => 'Giữ nguyên',
                'page_type' => 'home',
                'draft_data' => $pageData('Giữ nguyên')['pages'][0]['data'],
                'published_data' => $pageData('Giữ nguyên')['pages'][0]['data'],
                'draft_version' => 1,
                'published_version' => 1,
                'published_at' => now(),
            ]);
        });

        $templates = app(TemplateService::class);
        $this->assertFalse($templates->applyTemplateToTenant($template, $tenant, true));
        $this->assertFalse($templates->seedDefaultForTenant($tenant));
        $tenant->run(function () {
            $page = SitePage::query()->where('slug', 'home')->sole();
            $this->assertSame('Giữ nguyên', $page->published_title);
            $this->assertSame('Giữ nguyên', $page->published_data['content'][0]['props']['title']);
        });

        $subscription->forceFill(['plan_id' => $pro->id])->save();
        $this->assertTrue($templates->applyTemplateToTenant($template->fresh(), $tenant, true));
        $tenant->run(function () {
            $page = SitePage::query()->where('slug', 'home')->sole();
            $this->assertSame('Mẫu Pro', $page->published_title);
            $this->assertSame('Mẫu Pro', $page->published_data['content'][0]['props']['title']);
        });

        $pro->forceFill(['is_active' => false])->save();
        $this->assertFalse($templates->applyDefaultTemplate($tenant, true));
    }

    public function test_ineligible_default_template_falls_back_safely_for_new_shop(): void
    {
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro-fallback', 'price' => 200000, 'interval' => 'month', 'is_active' => true]);
        $template = PuckTemplate::create([
            'name' => 'Mẫu Pro mặc định',
            'slug' => 'mau-pro-mac-dinh',
            'required_plan_id' => $pro->id,
            'status' => 'published',
            'is_default' => true,
            'version' => 1,
            'data' => [
                'pages' => [[
                    'slug' => 'home',
                    'title' => 'Mẫu Pro',
                    'page_type' => 'home',
                    'data' => [
                        'content' => [['type' => 'RichTextSection', 'props' => ['id' => 'r1', 'title' => 'Mẫu Pro']]],
                        'root' => ['props' => ['title' => 'Mẫu Pro']],
                    ],
                ]],
            ],
        ]);

        $tenant = $this->makeTenant('fresh-fallback-shop');

        (new SeedTenantSitePages($tenant))->handle();

        $tenant->run(function () {
            $home = SitePage::query()->where('slug', 'home')->first();
            $this->assertNotNull($home);
            $this->assertSame('Trang chủ', $home->published_title);
            $this->assertNotSame('Mẫu Pro', $home->published_data['content'][0]['props']['title'] ?? null);
            $this->assertGreaterThanOrEqual(1, SitePage::query()->count());
        });
        $this->assertSame('published', $template->fresh()->status);
    }

    public function test_premium_puck_component_entitlement_is_enforced_on_real_site_page_writes(): void
    {
        $free = Plan::create(['name' => 'Free', 'slug' => 'free-http', 'price' => 0, 'interval' => 'month', 'features' => []]);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro-http', 'price' => 100000, 'interval' => 'month', 'features' => ['premium_components']]);
        PuckComponent::updateOrCreate(
            ['key' => 'HeroSection'],
            ['name' => 'HeroSection', 'is_enabled' => true, 'is_premium' => true],
        );
        $tenant = $this->makeTenant('puck-http-shop');
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $free->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        $baseData = [
            'content' => [['type' => 'HeroSection', 'props' => ['id' => 'h1', 'title' => 'Gốc']]],
            'root' => ['props' => ['title' => 'Home']],
        ];
        $premiumData = [
            'content' => [['type' => 'HeroSection', 'props' => ['id' => 'h1', 'title' => 'Premium']]],
            'root' => ['props' => ['title' => 'Home']],
        ];
        $tenant->run(function () use ($baseData) {
            SitePage::create([
                'slug' => 'home-http',
                'title' => 'Home',
                'page_type' => 'home',
                'draft_data' => $baseData,
                'published_data' => $baseData,
                'draft_version' => 1,
                'published_version' => 1,
                'published_at' => now(),
            ]);
        });

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->putJson($this->adminUrl('admin/site-pages/home-http/draft'), [
            'expected_version' => 1,
            'data' => $premiumData,
        ])->assertStatus(422)->assertJsonValidationErrors('data');

        $subscription->forceFill(['plan_id' => $pro->id])->save();
        $this->putJson($this->adminUrl('admin/site-pages/home-http/draft'), [
            'expected_version' => 1,
            'data' => $premiumData,
        ])->assertOk()->assertJsonPath('data.draft_version', 2);

        $this->postJson($this->adminUrl('admin/site-pages/home-http/publish'), ['expected_version' => 2])
            ->assertOk()->assertJsonPath('data.published_version', 2);

        $subscription->forceFill(['plan_id' => $free->id])->save();
        $this->putJson($this->adminUrl('admin/site-pages/home-http/draft'), [
            'expected_version' => 2,
            'data' => [
                'content' => [['type' => 'HeroSection', 'props' => ['id' => 'h1', 'title' => 'Premium 2']]],
                'root' => ['props' => ['title' => 'Home']],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('data');

        $tenant->run(function () {
            $page = SitePage::query()->where('slug', 'home-http')->sole();
            $this->assertSame(2, (int) $page->published_version);
            $this->assertSame('Premium', $page->published_data['content'][0]['props']['title']);
        });
    }
}
