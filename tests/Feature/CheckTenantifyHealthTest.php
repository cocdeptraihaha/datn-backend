<?php

namespace Tests\Feature;

use App\Console\Commands\CheckTenantifyHealth;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\Platform\HealthCheckDns;
use App\Services\Platform\HealthCheckHttp;
use App\Support\HealthCheckDomains;
use Database\Factories\TenantFactory;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\EasyHandle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckTenantifyHealthTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = 'tenantify.example.org';

    private const API = 'api.'.self::ROOT;

    private HealthCheckDns $dns;

    /** @var array<string, string> */
    private array $storeIds = [];

    /** @var array<string, list<string>> */
    private array $dnsOverrides = [];

    /** @var list<string> */
    private array $dnsQueries = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.root_domain' => self::ROOT,
            'tenancy.api_domain' => self::API,
            'tenancy.platform_domain' => 'platform.'.self::ROOT,
            'tenancy.central_domains' => [self::ROOT, self::API, 'platform.'.self::ROOT],
            'tenancy.bootstrappers' => [],
        ]);

        Http::preventStrayRequests();
        $this->dns = \Mockery::mock(HealthCheckDns::class);
        $this->dns->shouldReceive('addresses')->andReturnUsing(function (string $host): array {
            $this->dnsQueries[] = $host;

            // Synthetic DNS result; Http::fake prevents any external connection.
            return $this->dnsOverrides[$host] ?? ['8.8.8.8'];
        });
        $this->app->instance(HealthCheckDns::class, $this->dns);
    }

    public function test_discovers_all_active_managed_hosts_and_verifies_each_identity_and_anonymous_gate(): void
    {
        $this->tenant('one', 'active', ['one.'.self::ROOT, 'one-alias.'.self::ROOT]);
        $this->tenant('two', 'active', ['two.'.self::ROOT]);
        $this->tenant('suspended', 'suspended', ['suspended.'.self::ROOT]);
        $this->tenant('pool', 'provisioning', ['pool.'.self::ROOT]);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();

        $this->assertSame(0, $exit);
        $this->assertSame(2, $summary['active_tenants']);
        $this->assertSame(1, $summary['suspended_tenants']);
        $this->assertSame(1, $summary['other_inactive_tenants']);
        $this->assertSame(3, $summary['managed_hosts']);
        $this->assertSame(3, $summary['healthy_hosts']);
        $this->assertSame(2, $summary['active_with_verified_managed_host']);
        $this->assertSame(0, $summary['active_without_verified_managed_host']);
        $this->assertSame(0, $summary['active_with_subscription_closed_only_managed_host']);
        $this->assertSame('all_discovered_active_managed_hosts_healthy', $summary['storefront_coverage']);
        $this->assertSame('required_probes_passed', $summary['overall_status']);
        $this->assertSame('passed', $summary['merchant_auth_gate']);
        $this->assertSame('passed', $summary['platform_auth_gate']);
        Http::assertSentCount(14);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'suspended.') || str_contains($request->url(), 'pool.'));
        foreach (['one', 'one-alias', 'two'] as $label) {
            $host = $label.'.'.self::ROOT;
            Http::assertSent(fn (Request $request): bool => $request->url() === 'https://'.$host.'/');
            Http::assertSent(fn (Request $request): bool => $request->url() === 'https://'.self::API.'/api/shop-info' && $request->hasHeader('X-Tenant-Host', $host));
        }
        Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization') || $request->hasHeader('Cookie') || $request->method() !== 'GET');
        $this->assertDatabaseCount('tenant_domains', 0);
    }

    public function test_reports_custom_and_unverified_domains_not_covered_without_probing_them(): void
    {
        $tenant = $this->tenant('one', 'active', ['one.'.self::ROOT, 'customer.example.net', 'unverified.'.self::ROOT]);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'customer.example.net', 'kind' => 'custom', 'status' => 'verified']);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'unverified.'.self::ROOT, 'kind' => 'subdomain', 'status' => 'pending']);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'unrouted.'.self::ROOT, 'kind' => 'subdomain', 'status' => 'verified']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();

        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['healthy_hosts']);
        $this->assertSame(1, $summary['custom_domains_unchecked']);
        $this->assertSame(1, $summary['unverified_domains_unchecked']);
        $this->assertSame(1, $summary['unrouted_domains_unchecked']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
        $this->assertSame('required_probes_passed_with_incomplete_coverage', $summary['overall_status']);
        Http::assertSentCount(8);
        foreach (['customer.example.net', 'unverified.'.self::ROOT, 'unrouted.'.self::ROOT] as $host) {
            $this->assertNotContains($host, $this->dnsQueries);
            Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), $host) || $request->hasHeader('X-Tenant-Host', $host));
        }
        $this->assertDatabaseCount('tenant_domains', 3);
    }

    public function test_active_without_registered_domain_fails_and_no_active_tenant_is_explicit_skip(): void
    {
        $this->tenant('suspended', 'suspended', ['suspended.'.self::ROOT]);
        $this->fakeHealthy();
        [$exit, $summary, $output] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame('skipped_no_eligible_managed_host', $summary['storefront_coverage']);
        $this->assertStringContainsString('Not a storefront pass', $output);
        Http::assertSentCount(5);

        $this->tenant('missing', 'active', []);
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['active_without_domains']);
        $this->assertSame(0, $summary['healthy_hosts']);
    }

    public function test_wrong_identity_redirect_and_bad_auth_gate_are_not_successes(): void
    {
        $host = 'one.'.self::ROOT;
        $this->tenant('one', 'active', [$host]);
        $this->fakeHealthy(function (Request $request) use ($host) {
            if ($request->url() === 'https://'.$host.'/') {
                return Http::response('', 302, ['Location' => 'http://127.0.0.1/private']);
            }
            if ($request->url() === 'https://'.self::API.'/api/storefront-status') {
                return Http::response(['data' => ['tenant' => 'wrong', 'tenant_id' => 'wrong', 'status' => 'active', 'open_for_sales' => true]], 200);
            }
            if ($request->url() === 'https://'.self::API.'/api/admin/access-context') {
                return Http::response(['data' => []], 200);
            }

            return null;
        });

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame('failed', $summary['merchant_auth_gate']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '127.0.0.1'));
    }

    public function test_planned_maintenance_is_reachable_but_not_a_healthy_storefront_pass(): void
    {
        $host = 'one.'.self::ROOT;
        $this->tenant('one', 'active', [$host]);
        $this->fakeHealthy(fn (Request $request) => match ($request->url()) {
            'https://'.self::API.'/api/maintenance-status/storefront' => Http::response(['enabled' => true, 'message' => 'Fixture maintenance'], 200),
            'https://'.$host.'/' => Http::response('maintenance', 503),
            'https://'.self::API.'/api/storefront-status', 'https://'.self::API.'/api/shop-info' => Http::response(['code' => 'maintenance', 'scope' => 'storefront'], 503),
            default => null,
        });

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertTrue($summary['storefront_maintenance']);
        $this->assertSame(1, $summary['maintenance_hosts']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
        $this->assertSame('required_probes_passed_with_incomplete_coverage', $summary['overall_status']);
    }

    public function test_malicious_domains_and_private_dns_never_connect(): void
    {
        $private = 'private.'.self::ROOT;
        $this->tenant('one', 'active', ['evil@'.self::ROOT, 'https://bad.'.self::ROOT.'/x', 'api.'.self::ROOT, 'outside.example.net', $private]);
        $this->dnsOverrides[$private] = ['8.8.8.8', '127.0.0.1'];
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(3, $summary['invalid_domains_unchecked']);
        $this->assertSame(1, $summary['custom_domains_unchecked']);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertNotContains('outside.example.net', $this->dnsQueries);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://'.$private.'/' || str_contains($request->url(), 'outside.example.net'));
        $this->assertNull(HealthCheckDomains::hostname('one.'.self::ROOT."\r\n"));
        $this->assertFalse(HealthCheckDomains::isManaged('a.b.'.self::ROOT));

        $probe = app(HealthCheckHttp::class);
        foreach (['127.0.0.1', '169.254.169.254', '100.64.1.1', '0.0.0.0', '224.0.0.1', '239.255.255.250'] as $ip) {
            $this->dnsOverrides[$private] = [$ip];
            $this->assertSame('dns_non_global_address', $probe->get($private, '/')['error']);
        }

        $this->assertSame('host_or_path_not_allowed', $probe->get('outside.example.net', '/')['error']);
        $this->assertSame('host_or_path_not_allowed', $probe->get(self::API, '/api/storefront-status', 'outside.example.net')['error']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '127.0.0.1') || str_contains($request->url(), '169.254.'));
    }

    public function test_identity_mismatch_alone_fails_even_with_healthy_http_and_auth_gate(): void
    {
        $this->tenant('one', 'active', ['one.'.self::ROOT]);
        $this->fakeHealthy(fn (Request $request) => $request->url() === 'https://'.self::API.'/api/shop-info'
            ? Http::response(['data' => ['tenant' => ['one'], 'tenant_id' => 'one', 'domain' => 'one.'.self::ROOT, 'status' => 'active']], 200)
            : null);

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertSame('passed', $summary['merchant_auth_gate']);
    }

    public function test_invalid_pending_metadata_is_uncovered_not_a_required_managed_host_failure(): void
    {
        $tenant = $this->tenant('one', 'active', ['one.'.self::ROOT]);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'https://bad.example.net/path', 'kind' => 'custom', 'status' => 'pending']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['invalid_domains_unchecked']);
        $this->assertSame(0, $summary['invalid_registered_domains']);
        $this->assertSame(1, $summary['healthy_hosts']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
        $this->assertSame('required_probes_passed_with_incomplete_coverage', $summary['overall_status']);
        Http::assertSentCount(8);
    }

    public function test_unsafe_central_domain_fails_before_dns_or_network(): void
    {
        config(['tenancy.root_domain' => 'localhost', 'tenancy.api_domain' => 'api.localhost']);
        Http::fake();
        $this->assertSame(1, Artisan::call('tenantify:health-check'));
        $this->assertStringContainsString('configured public API domain', Artisan::output());
        Http::assertNothingSent();
        $this->assertSame([], $this->dnsQueries);
    }

    public function test_transport_options_pin_curl_and_reject_encoding_or_oversize_without_network(): void
    {
        // Construct a real Guzzle cURL handle using the exact options, never execute it.
        $probe = app(HealthCheckHttp::class);
        $method = new \ReflectionMethod(HealthCheckHttp::class, 'transportOptions');
        $options = $method->invoke($probe, self::API, '8.8.8.8', 65536);
        $this->assertFalse($options['allow_redirects']);
        $this->assertFalse($options['decode_content']);
        $this->assertTrue($options['verify']);
        $this->assertSame(['no' => [self::API]], $options['proxy']);
        $this->assertSame([self::API.':443:8.8.8.8'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['https'], $options['protocols']);
        $this->assertTrue($options['progress'](0, 65537));
        $factory = new CurlFactory(1);
        $easy = $factory->create(new \GuzzleHttp\Psr7\Request('GET', 'https://'.self::API.'/up'), $options + ['connect_timeout' => 2, 'timeout' => 5]);
        $this->assertInstanceOf(EasyHandle::class, $easy);
        $factory->release($easy);

        Http::fakeSequence()->push('fixture', 200, ['Content-Encoding' => 'gzip'])->push(str_repeat('a', 65537), 200);
        $this->assertSame('unexpected_content_encoding', $probe->get(self::API, '/up')['error']);
        $this->assertSame('response_too_large', $probe->get(self::API, '/up')['error']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept-Encoding', 'identity'));
    }

    public function test_active_custom_only_is_explicitly_uncovered_without_external_probe(): void
    {
        $tenant = $this->tenant('one', 'active', ['customer.example.net']);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'customer.example.net', 'kind' => 'custom', 'status' => 'verified']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['custom_domains_unchecked']);
        $this->assertSame(1, $summary['active_without_eligible_managed_host']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame('skipped_no_eligible_managed_host', $summary['storefront_coverage']);
        Http::assertSentCount(5);
        $this->assertNotContains('customer.example.net', $this->dnsQueries);
    }

    public function test_confirmed_concurrent_suspension_is_closed_not_healthy(): void
    {
        $host = 'one.'.self::ROOT;
        $tenant = $this->tenant('one', 'active', [$host]);
        $this->fakeHealthy(function (Request $request) use ($tenant, $host) {
            if ($request->url() === 'https://'.self::API.'/api/storefront-status') {
                // Simulate a concurrent operator action on the isolated test fixture only.
                Tenant::query()->whereKey($tenant->id)->update(['status' => 'suspended']);

                return Http::response(['data' => ['tenant' => 'one', 'tenant_id' => 'one', 'status' => 'suspended', 'open_for_sales' => false]], 200);
            }
            if ($request->url() === 'https://'.self::API.'/api/shop-info') {
                return Http::response(['data' => ['tenant' => 'one', 'tenant_id' => 'one', 'status' => 'suspended', 'domain' => $host]], 200);
            }

            return null;
        });
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['closed_hosts']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
    }

    public function test_confirmed_subscription_closure_is_reachable_not_open_or_failed(): void
    {
        $host = 'one.'.self::ROOT;
        $tenant = $this->tenant('one', 'active', [$host]);
        $owner = User::factory()->create();
        $plan = Plan::create(['name' => 'Health fixture', 'slug' => 'health-fixture', 'price' => 100000, 'interval' => 'month']);
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subSecond(),
        ]);

        $this->fakeHealthy(function (Request $request) use ($host) {
            if (in_array($request->url(), [
                'https://'.self::API.'/api/storefront-status', 'https://'.self::API.'/api/shop-info',
            ], true)) {
                return Http::response(['data' => [
                    'tenant' => 'one', 'tenant_id' => 'one', 'status' => 'active', 'domain' => $host,
                    'open_for_sales' => false, 'notice' => ['code' => 'subscription_required'],
                ]], 200);
            }

            return null;
        });

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['subscription_closed_hosts']);
        $this->assertSame(1, $summary['active_with_verified_managed_host']);
        $this->assertSame(1, $summary['active_with_subscription_closed_only_managed_host']);
        $this->assertSame(0, $summary['active_without_verified_managed_host']);
        $this->assertSame(1, $summary['active_without_healthy_managed_host']);
        $this->assertSame(0, $summary['closed_hosts']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame(0, $summary['failed_hosts']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
        $this->assertSame('required_probes_passed_with_incomplete_coverage', $summary['overall_status']);

        // A shop with a valid plan must not have an unexplained closure
        // accepted as an expected subscription block.
        $subscription->update(['ends_at' => now()->addDay()]);
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(0, $summary['subscription_closed_hosts']);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertSame(1, $summary['active_without_verified_managed_host']);

    }

    public function test_verified_open_and_closed_aliases_count_tenants_separately_from_hosts(): void
    {
        $expired = $this->tenant('expired', 'active', ['expired.'.self::ROOT, 'expired-alias.'.self::ROOT]);
        $this->tenant('paid', 'active', ['paid.'.self::ROOT]);
        Subscription::query()->where('tenant_id', $expired->id)->update(['ends_at' => now()->subSecond()]);
        $this->fakeHealthy(function (Request $request) {
            $host = $request->header('X-Tenant-Host')[0] ?? '';
            if (str_starts_with($host, 'expired') && in_array($request->url(), [
                'https://'.self::API.'/api/storefront-status', 'https://'.self::API.'/api/shop-info',
            ], true)) {
                return Http::response(['data' => [
                    'tenant' => 'expired', 'tenant_id' => 'expired', 'status' => 'active', 'domain' => $host,
                    'open_for_sales' => false, 'notice' => ['code' => 'subscription_required'],
                ]], 200);
            }

            return null;
        });
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame(2, $summary['active_tenants']);
        $this->assertSame(3, $summary['managed_hosts']);
        $this->assertSame(1, $summary['healthy_hosts']);
        $this->assertSame(2, $summary['subscription_closed_hosts']);
        $this->assertSame(1, $summary['active_with_subscription_closed_only_managed_host']);
        $this->assertSame(1, $summary['active_with_healthy_managed_host']);
        $this->assertSame(2, $summary['active_with_verified_managed_host']);
        $this->assertSame(0, $summary['active_without_verified_managed_host']);
        $this->assertSame(0, $summary['active_with_mixed_sale_policy_managed_hosts']);
    }

    public function test_subscription_closure_with_wrong_identity_is_not_verified(): void
    {
        $tenant = $this->tenant('one', 'active', ['one.'.self::ROOT]);
        Subscription::query()->where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->fakeHealthy(function (Request $request) {
            if (in_array($request->url(), ['https://'.self::API.'/api/storefront-status', 'https://'.self::API.'/api/shop-info'], true)) {
                return Http::response(['data' => [
                    'tenant' => 'other', 'tenant_id' => 'other', 'status' => 'active', 'domain' => 'one.'.self::ROOT,
                    'open_for_sales' => false, 'notice' => ['code' => 'subscription_required'],
                ]], 200);
            }

            return null;
        });
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertSame(0, $summary['subscription_closed_hosts']);
        $this->assertSame(1, $summary['active_without_verified_managed_host']);
    }

    public function test_stale_open_api_for_expired_subscription_fails_health(): void
    {
        $tenant = $this->tenant('one', 'active', ['one.'.self::ROOT]);
        Subscription::query()->where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->fakeHealthy();
        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['failed_hosts']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame(1, $summary['active_without_verified_managed_host']);
    }

    public function test_expired_command_deadline_does_not_start_another_probe(): void
    {
        $command = new CheckTenantifyHealth;
        (new \ReflectionProperty($command, 'deadline'))->setValue($command, 0.0);
        $method = new \ReflectionMethod($command, 'probe');
        $result = $method->invoke($command, app(HealthCheckHttp::class), self::API, '/up');
        $this->assertSame('deadline', $result['error']);
        Http::assertNothingSent();
        $this->assertSame([], $this->dnsQueries);
    }

    public function test_current_managed_store_with_syntactically_valid_legacy_aliases_is_partial_not_failed(): void
    {
        $managed = 'one.'.self::ROOT;
        $tenant = $this->tenant('one', 'active', [$managed, 'one.localhost', 'old.test']);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'one.localhost', 'kind' => 'subdomain', 'status' => 'verified']);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => 'metadata-only.local', 'kind' => 'subdomain', 'status' => 'verified']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['healthy_hosts']);
        $this->assertSame(1, $summary['active_with_healthy_managed_host']);
        $this->assertSame(3, $summary['legacy_nonpublic_aliases_unchecked']);
        $this->assertSame(2, $summary['legacy_registered_aliases_unchecked']);
        $this->assertSame(1, $summary['legacy_metadata_only_aliases_unchecked']);
        $this->assertSame(0, $summary['invalid_registered_domains']);
        $this->assertSame('required_probes_passed_with_incomplete_coverage', $summary['overall_status']);
        $this->assertSame('incomplete', $summary['storefront_coverage']);
        Http::assertSentCount(8);
        foreach (['one.localhost', 'old.test', 'metadata-only.local'] as $legacy) {
            $this->assertNotContains($legacy, $this->dnsQueries);
            $this->assertNull(HealthCheckDomains::hostname($legacy));
            $this->assertSame($legacy, HealthCheckDomains::legacyNonPublicAlias($legacy));
            Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), $legacy) || $request->hasHeader('X-Tenant-Host', $legacy));
        }
    }

    public function test_legacy_only_active_store_does_not_pass_required_managed_coverage(): void
    {
        $this->tenant('one', 'active', ['one.localhost']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['legacy_registered_aliases_unchecked']);
        $this->assertSame(1, $summary['active_without_eligible_managed_host']);
        $this->assertSame(1, $summary['active_without_healthy_managed_host']);
        $this->assertSame(0, $summary['healthy_hosts']);
        $this->assertSame('failed', $summary['overall_status']);
        Http::assertSentCount(5);
        $this->assertNotContains('one.localhost', $this->dnsQueries);
    }

    public function test_invalid_authoritative_current_root_or_malformed_alias_still_fails_even_with_healthy_host(): void
    {
        config(['tenancy.central_domains' => [self::ROOT, self::API, 'platform.'.self::ROOT, 'platform.localhost']]);
        $this->tenant('one', 'active', ['one.'.self::ROOT, 'api.'.self::ROOT, 'nested.one.'.self::ROOT, 'bad/path', 'platform.localhost']);
        $this->fakeHealthy();

        [$exit, $summary] = $this->runHealth();
        $this->assertSame(1, $exit);
        $this->assertSame(1, $summary['healthy_hosts']);
        $this->assertSame(4, $summary['invalid_registered_domains']);
        $this->assertSame(1, $summary['invalid_registered_malformed']);
        $this->assertSame(3, $summary['invalid_registered_current_root_or_reserved']);
        $this->assertSame(0, $summary['legacy_nonpublic_aliases_unchecked']);
        $this->assertSame('failed', $summary['overall_status']);
        Http::assertSentCount(8);
        $this->assertNotContains('nested.one.'.self::ROOT, $this->dnsQueries);
        $this->assertNotContains('platform.localhost', $this->dnsQueries);
        $this->assertNull(HealthCheckDomains::legacyNonPublicAlias('bad/path'));
        $this->assertNull(HealthCheckDomains::legacyNonPublicAlias('127.0.0.1'));
        $this->assertNull(HealthCheckDomains::legacyNonPublicAlias('evil@old.localhost'));
    }

    /** @param  list<string>  $domains */
    private function tenant(string $id, string $status, array $domains): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => $status]));
        if ($status === 'active') {
            $plan = Plan::firstOrCreate(['slug' => 'entitled-health-fixture'], [
                'name' => 'Entitled health fixture', 'price' => 100000, 'interval' => 'month', 'is_active' => true,
            ]);
            Subscription::create([
                'tenant_id' => $tenant->id, 'user_id' => User::factory()->create()->id, 'plan_id' => $plan->id,
                'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
            ]);
        }
        foreach ($domains as $domain) {
            $tenant->domains()->create(['domain' => $domain]);
            $this->storeIds[$domain] = $id;
        }

        return $tenant;
    }

    private function fakeHealthy(?\Closure $override = null): void
    {
        Http::fake(function (Request $request) use ($override) {
            $custom = $override ? $override($request) : null;
            if ($custom !== null) {
                return $custom;
            }

            $url = $request->url();
            $apiUrl = 'https://'.self::API;
            if ($url === $apiUrl.'/up') {
                return Http::response('OK', 200);
            }
            if (in_array($url, [$apiUrl.'/api/maintenance-status/storefront', $apiUrl.'/api/maintenance-status/merchant_admin'], true)) {
                return Http::response(['enabled' => false, 'message' => ''], 200);
            }
            if (in_array($url, [$apiUrl.'/api/admin/access-context', $apiUrl.'/api/superadmin/access-context'], true)) {
                return Http::response(['message' => 'Unauthenticated.'], 401);
            }

            if (in_array($url, [$apiUrl.'/api/storefront-status', $apiUrl.'/api/shop-info'], true)) {
                $host = $request->header('X-Tenant-Host')[0] ?? '';
                $id = $this->storeIds[$host] ?? 'unknown';

                return Http::response(['data' => ['tenant' => $id, 'tenant_id' => $id, 'status' => 'active', 'open_for_sales' => true, 'domain' => $host]], 200);
            }

            foreach ($this->storeIds as $host => $id) {
                if ($url === 'https://'.$host.'/') {
                    return Http::response('<html>Fixture storefront</html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
                }
            }

            throw new \RuntimeException('Unexpected fixture HTTP URL');
        });
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function runHealth(): array
    {
        $exit = Artisan::call('tenantify:health-check');
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/HEALTH_CHECK_SUMMARY (\{.+\})/', $output);
        preg_match('/HEALTH_CHECK_SUMMARY (\{.+\})/', $output, $matches);

        return [$exit, json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR), $output];
    }
}
