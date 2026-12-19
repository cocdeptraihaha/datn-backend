<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantDomain;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Stancl\Tenancy\Database\Models\Domain;
use Tests\TestCase;

class RebaseTenantDomainsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $tenant->domains()->create(['domain' => 'shop-a.localhost']);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
            '--dry-run' => true,
        ])->expectsOutputToContain('would create shop-a.tenantify.id.vn')
            ->assertSuccessful();

        $this->assertDatabaseMissing('domains', ['domain' => 'shop-a.tenantify.id.vn']);
        $this->assertDatabaseHas('domains', ['domain' => 'shop-a.localhost']);
    }

    public function test_rebase_creates_target_domain_and_is_idempotent(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $tenant->domains()->create(['domain' => 'shop-a.localhost']);

        $other = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $other->domains()->create(['domain' => 'custom.example.com']);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
        ])->assertSuccessful();

        $this->assertDatabaseHas('domains', [
            'domain' => 'shop-a.tenantify.id.vn',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('tenant_domains', [
            'domain' => 'shop-a.tenantify.id.vn',
            'tenant_id' => $tenant->id,
            'kind' => 'subdomain',
            'status' => 'verified',
        ]);
        $this->assertDatabaseHas('domains', ['domain' => 'shop-a.localhost']);
        $this->assertDatabaseHas('domains', ['domain' => 'custom.example.com']);
        $this->assertDatabaseMissing('domains', ['domain' => 'custom.example.com.tenantify.id.vn']);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
        ])->expectsOutputToContain('created=0 existing=1')
            ->assertSuccessful();

        $this->assertSame(
            1,
            Domain::query()->where('domain', 'shop-a.tenantify.id.vn')->count(),
        );
        $this->assertSame(
            1,
            TenantDomain::query()->where('domain', 'shop-a.tenantify.id.vn')->count(),
        );
    }

    public function test_rejects_identical_suffixes(): void
    {
        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'localhost',
        ])->expectsOutputToContain('identical')
            ->assertFailed();
    }

    public function test_conflicts_in_either_table_fail_before_any_write_even_in_dry_run(): void
    {
        $clean = $this->tenant('clean-shop', 'clean-shop.localhost');
        $this->tenant('domain-shop', 'domain-shop.localhost');
        $this->tenant('mirror-shop', 'mirror-shop.localhost');
        $domainOwner = $this->tenant('domain-owner');
        $mirrorOwner = $this->tenant('mirror-owner');

        Domain::create(['domain' => 'domain-shop.tenantify.id.vn', 'tenant_id' => $domainOwner->id]);
        TenantDomain::create([
            'tenant_id' => $mirrorOwner->id,
            'domain' => 'mirror-shop.tenantify.id.vn',
            'kind' => 'subdomain',
            'status' => 'verified',
        ]);

        foreach ([['--dry-run' => true], []] as $options) {
            $command = $this->artisan('tenancy:rebase-domains', $options + [
                '--from' => 'localhost',
                '--to' => 'tenantify.id.vn',
            ]);

            $command->expectsOutputToContain('already owned by another tenant in domains')
                ->expectsOutputToContain('already owned by another tenant in tenant_domains')
                ->assertFailed();

            $this->assertDatabaseMissing('domains', ['domain' => 'clean-shop.tenantify.id.vn']);
            $this->assertDatabaseMissing('tenant_domains', ['domain' => 'clean-shop.tenantify.id.vn']);
            $this->assertDatabaseHas('domains', ['domain' => 'clean-shop.localhost', 'tenant_id' => $clean->id]);
        }
    }

    public function test_reserved_central_targets_fail_before_writes_including_dry_run(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.platform_domain' => 'platform.tenantify.id.vn',
            'tenancy.api_domain' => 'api.tenantify.id.vn',
            'tenancy.central_domains' => [
                'tenantify.id.vn',
                'platform.tenantify.id.vn',
                'api.tenantify.id.vn',
                '127.0.0.1',
            ],
        ]);

        $this->tenant('clean-shop', 'clean-shop.localhost');
        $this->tenant('platform-shop', 'platform.localhost');
        $this->tenant('ipn-shop', 'ipn-sandbox.localhost');

        foreach ([['--dry-run' => true], []] as $options) {
            $this->artisan('tenancy:rebase-domains', $options + [
                '--from' => 'localhost',
                '--to' => 'tenantify.id.vn',
            ])->expectsOutputToContain('reserved central hostname')
                ->assertFailed();

            $this->assertDatabaseMissing('domains', ['domain' => 'clean-shop.tenantify.id.vn']);
            $this->assertDatabaseMissing('tenant_domains', ['domain' => 'clean-shop.tenantify.id.vn']);
            $this->assertDatabaseMissing('domains', ['domain' => 'platform.tenantify.id.vn']);
            $this->assertDatabaseMissing('tenant_domains', ['domain' => 'platform.tenantify.id.vn']);
            $this->assertDatabaseMissing('domains', ['domain' => 'ipn-sandbox.tenantify.id.vn']);
            $this->assertDatabaseMissing('tenant_domains', ['domain' => 'ipn-sandbox.tenantify.id.vn']);
            $this->assertDatabaseHas('domains', ['domain' => 'platform.localhost']);
            $this->assertDatabaseHas('domains', ['domain' => 'ipn-sandbox.localhost']);
        }
    }

    public function test_missing_mirror_is_planned_and_repaired_on_retry(): void
    {
        $tenant = $this->tenant('shop-a', 'shop-a.localhost');
        $tenant->domains()->create(['domain' => 'shop-a.tenantify.id.vn']);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
            '--dry-run' => true,
        ])->expectsOutputToContain('would repair mirror shop-a.tenantify.id.vn')
            ->assertSuccessful();

        $this->assertDatabaseMissing('tenant_domains', ['domain' => 'shop-a.tenantify.id.vn']);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
        ])->expectsOutputToContain('repaired mirror shop-a.tenantify.id.vn')
            ->expectsOutputToContain('created=0 existing=0 repaired=1')
            ->assertSuccessful();

        $this->assertDatabaseHas('tenant_domains', [
            'tenant_id' => $tenant->id,
            'domain' => 'shop-a.tenantify.id.vn',
            'kind' => 'subdomain',
            'status' => 'verified',
            'ssl_status' => 'valid',
        ]);
        $this->assertSame(1, Domain::query()->where('domain', 'shop-a.tenantify.id.vn')->count());
        $this->assertDatabaseHas('domains', ['domain' => 'shop-a.localhost', 'tenant_id' => $tenant->id]);

        $this->artisan('tenancy:rebase-domains', [
            '--from' => 'localhost',
            '--to' => 'tenantify.id.vn',
        ])->expectsOutputToContain('created=0 existing=1 repaired=0')
            ->assertSuccessful();
    }

    private function tenant(string $id, ?string $domain = null): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => 'active']));

        if ($domain !== null) {
            $tenant->domains()->create(['domain' => $domain]);
        }

        return $tenant;
    }
}
