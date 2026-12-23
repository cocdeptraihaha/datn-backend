<?php

namespace Tests\Feature;

use App\Jobs\SeedTenantSitePages;
use App\Models\Plan;
use App\Models\PuckTemplate;
use App\Models\SitePage;
use App\Models\Tenant;
use App\Services\Platform\Contracts\DnsLookup;
use App\Services\Platform\Contracts\SslProbe;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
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
}
