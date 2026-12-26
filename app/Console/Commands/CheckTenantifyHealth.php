<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Platform\HealthCheckHttp;
use App\Services\Platform\TenantEntitlementService;
use App\Support\HealthCheckDomains;
use App\Support\TenantDomains;
use Illuminate\Console\Command;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

class CheckTenantifyHealth extends Command
{
    protected $signature = 'tenantify:health-check';

    protected $description = 'Verify public API readiness, anonymous admin gates and automatically discovered managed storefronts';

    private const MAX_SECONDS = 300;

    private float $deadline;

    public function handle(HealthCheckHttp $http): int
    {
        $start = (hrtime(true) / 1000000000);
        $this->deadline = $start + self::MAX_SECONDS;
        $api = HealthCheckDomains::api();

        if (tenancy()->initialized || $api === null) {
            $this->error('HEALTH_CHECK_FAILED: central context and configured public API domain are required.');

            return self::FAILURE;
        }

        $summary = [
            'api_up' => 'failed',
            'storefront_maintenance' => null,
            'merchant_admin_maintenance' => null,
            'merchant_auth_gate' => 'failed',
            'platform_auth_gate' => 'failed',
            'active_tenants' => 0,
            'suspended_tenants' => 0,
            'other_inactive_tenants' => 0,
            'managed_hosts' => 0,
            'healthy_hosts' => 0,
            'maintenance_hosts' => 0,
            'closed_hosts' => 0,
            'subscription_closed_hosts' => 0,
            'failed_hosts' => 0,
            'deadline_unchecked_hosts' => 0,
            'custom_domains_unchecked' => 0,
            'unverified_domains_unchecked' => 0,
            'unrouted_domains_unchecked' => 0,
            'invalid_domains_unchecked' => 0,
            'invalid_registered_domains' => 0,
            'invalid_registered_malformed' => 0,
            'invalid_registered_current_root_or_reserved' => 0,
            'legacy_nonpublic_aliases_unchecked' => 0,
            'legacy_registered_aliases_unchecked' => 0,
            'legacy_metadata_only_aliases_unchecked' => 0,
            'active_without_domains' => 0,
            'active_without_eligible_managed_host' => 0,
            'active_with_healthy_managed_host' => 0,
            'active_without_healthy_managed_host' => 0,
            'active_with_verified_managed_host' => 0,
            'active_without_verified_managed_host' => 0,
            'active_with_subscription_closed_only_managed_host' => 0,
            'active_with_mixed_sale_policy_managed_hosts' => 0,
            'storefront_coverage' => 'not_checked',
            'overall_status' => 'failed',
        ];

        $up = $this->probe($http, $api, '/up');
        if ($up['status'] === 200) {
            $summary['api_up'] = 'passed';
        }
        $this->line('api_up: '.$this->status($up));

        foreach (['storefront', 'merchant_admin'] as $surface) {
            $result = $this->probe($http, $api, '/api/maintenance-status/'.$surface);
            $data = $result['json'];
            if ($result['status'] === 200 && is_array($data)
                && is_bool($data['enabled'] ?? null) && is_string($data['message'] ?? null)) {
                $summary[$surface.'_maintenance'] = $data['enabled'];
            }
            $this->line($surface.'_maintenance: '.$this->status($result).' state='
                .($summary[$surface.'_maintenance'] === null ? 'unverified' : ($summary[$surface.'_maintenance'] ? 'enabled' : 'disabled')));
        }

        foreach (['merchant' => '/api/admin/access-context', 'platform' => '/api/superadmin/access-context'] as $surface => $path) {
            $result = $this->probe($http, $api, $path);
            if ($result['status'] === 401 && is_array($result['json']) && is_string($result['json']['message'] ?? null)) {
                $summary[$surface.'_auth_gate'] = 'passed';
            }
            $this->line($surface.'_anonymous_auth_gate: '.$this->status($result).' expected=401');
        }

        try {
            // The domain registry is authoritative for routing. The verification table is read only;
            // managed subdomains may be provisioned before their lazy verification metadata exists.
            $summary['suspended_tenants'] = Tenant::query()->where('status', 'suspended')->count();
            $summary['other_inactive_tenants'] = Tenant::query()->whereNotIn('status', ['active', 'suspended'])->count();
            Tenant::query()->where('status', 'active')
                ->select(['id', 'status'])
                ->with(['domains:id,tenant_id,domain', 'domainRequests:id,tenant_id,domain,kind,status'])
                ->chunkById(100, function ($tenants) use ($http, $api, &$summary): void {
                    foreach ($tenants as $tenant) {
                        $summary['active_tenants']++;
                        $this->checkTenant($tenant, $http, $api, $summary);
                    }
                });
        } catch (Throwable) {
            $this->error('HEALTH_CHECK_FAILED: central storefront discovery could not be completed.');
            $summary['storefront_coverage'] = 'discovery_failed';
            $summary['duration_ms'] = (int) round(((hrtime(true) / 1000000000) - $start) * 1000);
            $this->line('HEALTH_CHECK_SUMMARY '.json_encode($summary, JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }

        $uncovered = $summary['custom_domains_unchecked'] + $summary['unverified_domains_unchecked']
            + $summary['unrouted_domains_unchecked'] + $summary['invalid_domains_unchecked']
            + $summary['legacy_nonpublic_aliases_unchecked'] + $summary['active_without_eligible_managed_host'];
        $notHealthy = $summary['failed_hosts'] + $summary['deadline_unchecked_hosts'] + $summary['maintenance_hosts'] + $summary['closed_hosts'] + $summary['subscription_closed_hosts'];

        if ($summary['managed_hosts'] === 0) {
            $summary['storefront_coverage'] = 'skipped_no_eligible_managed_host';
            $this->warn('Storefront verification SKIPPED: no eligible active managed storefront. Not a storefront pass.');
        } elseif ($uncovered > 0 || $notHealthy > 0) {
            $summary['storefront_coverage'] = 'incomplete';
        } else {
            $summary['storefront_coverage'] = 'all_discovered_active_managed_hosts_healthy';
        }

        $failed = $summary['api_up'] !== 'passed'
            || $summary['storefront_maintenance'] === null
            || $summary['merchant_admin_maintenance'] === null
            || $summary['merchant_auth_gate'] !== 'passed'
            || $summary['platform_auth_gate'] !== 'passed'
            || $summary['failed_hosts'] > 0
            || $summary['deadline_unchecked_hosts'] > 0
            || $summary['active_without_domains'] > 0
            || $summary['active_without_eligible_managed_host'] > 0
            || $summary['active_with_mixed_sale_policy_managed_hosts'] > 0
            || $summary['invalid_registered_domains'] > 0;

        $summary['overall_status'] = $failed ? 'failed' : (
            $summary['storefront_coverage'] === 'all_discovered_active_managed_hosts_healthy'
            && $summary['merchant_admin_maintenance'] === false
                ? 'required_probes_passed'
                : 'required_probes_passed_with_incomplete_coverage'
        );
        if (! $failed && $summary['overall_status'] === 'required_probes_passed_with_incomplete_coverage') {
            $this->warn('HEALTH_CHECK_PARTIAL: unchecked, closed or maintenance surfaces are not full storefront/merchant UI passes.');
        }

        $summary['duration_ms'] = (int) round(((hrtime(true) / 1000000000) - $start) * 1000);
        $this->line('HEALTH_CHECK_SUMMARY '.json_encode($summary, JSON_THROW_ON_ERROR));
        $this->line('Admin checks verify anonymous API auth gates only; authenticated admin UI and billing are not exercised.');
        $this->line('Homepage checks verify HTTP 200/HTML and separate API tenant identity, not browser-rendered UI or checkout.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function checkTenant(Tenant $tenant, HealthCheckHttp $http, string $api, array &$summary): void
    {
        $registered = [];
        $metadata = [];
        $unchecked = [];
        $legacyRegistered = [];
        $legacyMetadata = [];

        foreach ($tenant->domainRequests as $request) {
            $raw = (string) $request->domain;
            $legacy = HealthCheckDomains::legacyNonPublicAlias($raw);
            if ($legacy !== null) {
                if (TenantDomains::isReserved($legacy)) {
                    $summary['invalid_domains_unchecked']++;
                } else {
                    $legacyMetadata[$legacy] = true;
                }

                continue;
            }
            $host = HealthCheckDomains::hostname($raw);
            if ($host === null || TenantDomains::isReserved($host)
                || (HealthCheckDomains::isUnderCurrentRoot($host) && ! HealthCheckDomains::isManaged($host))) {
                $summary['invalid_domains_unchecked']++;

                continue;
            }
            $metadata[$host] = (string) $request->status;
        }

        foreach ($tenant->domains as $domain) {
            // The configured Stancl domain model must be the actual Eloquent Domain.
            if (! $domain instanceof Domain) {
                $summary['invalid_domains_unchecked']++;
                $summary['invalid_registered_domains']++;
                $summary['invalid_registered_malformed']++;

                continue;
            }

            $raw = (string) $domain->domain;
            $legacy = HealthCheckDomains::legacyNonPublicAlias($raw);
            if ($legacy !== null) {
                if (TenantDomains::isReserved($legacy)) {
                    $summary['invalid_domains_unchecked']++;
                    $summary['invalid_registered_domains']++;
                    $summary['invalid_registered_current_root_or_reserved']++;
                } else {
                    $legacyRegistered[$legacy] = true;
                }

                continue;
            }
            $host = HealthCheckDomains::hostname($raw);
            if ($host === null) {
                $summary['invalid_domains_unchecked']++;
                $summary['invalid_registered_domains']++;
                $summary['invalid_registered_malformed']++;

                continue;
            }
            if (TenantDomains::isReserved($host)
                || (HealthCheckDomains::isUnderCurrentRoot($host) && ! HealthCheckDomains::isManaged($host))) {
                $summary['invalid_domains_unchecked']++;
                $summary['invalid_registered_domains']++;
                $summary['invalid_registered_current_root_or_reserved']++;

                continue;
            }
            $registered[$host] = true;
        }

        // Legacy aliases can remain from previous deployment roots. They are never
        // probed, never counted healthy and never allowed by the network policy.
        $summary['legacy_registered_aliases_unchecked'] += count($legacyRegistered);
        $summary['legacy_metadata_only_aliases_unchecked'] += count(array_diff_key($legacyMetadata, $legacyRegistered));
        $summary['legacy_nonpublic_aliases_unchecked'] += count($legacyRegistered + $legacyMetadata);

        if ($tenant->domains->isEmpty()) {
            $summary['active_without_domains']++;
        }

        $eligible = [];
        foreach (array_keys($registered) as $host) {
            if (! HealthCheckDomains::isManaged($host)) {
                $unchecked[$host] = 'custom';

                continue;
            }
            if (isset($metadata[$host]) && $metadata[$host] !== 'verified') {
                $unchecked[$host] = 'unverified';

                continue;
            }
            $eligible[] = $host;
        }

        foreach ($metadata as $host => $status) {
            if (isset($registered[$host])) {
                continue;
            }
            $unchecked[$host] = ! HealthCheckDomains::isManaged($host)
                ? 'custom'
                : ($status === 'verified' ? 'unrouted' : 'unverified');
        }

        foreach ($unchecked as $kind) {
            $summary[$kind.'_domains_unchecked']++;
        }

        if ($eligible === []) {
            $summary['active_without_eligible_managed_host']++;
        }

        $healthyForTenant = 0;
        $subscriptionClosedForTenant = 0;
        foreach ($eligible as $host) {
            $summary['managed_hosts']++;
            if ((hrtime(true) / 1000000000) >= $this->deadline) {
                $summary['deadline_unchecked_hosts']++;
                $this->warn('storefront='.$host.' outcome=unchecked_deadline');

                continue;
            }

            $home = $this->probe($http, $host, '/');
            $status = $this->probe($http, $api, '/api/storefront-status', $host);
            $info = $this->probe($http, $api, '/api/shop-info', $host);

            if (in_array('deadline', [$home['error'], $status['error'], $info['error']], true)) {
                $summary['deadline_unchecked_hosts']++;
                $outcome = 'unchecked_deadline';
            } else {
                $outcome = $this->storefrontOutcome($tenant, $host, $home, $status, $info, $summary['storefront_maintenance'] === true);
                $summary[$outcome.'_hosts']++;
                if ($outcome === 'healthy') {
                    $healthyForTenant++;
                } elseif ($outcome === 'subscription_closed') {
                    $subscriptionClosedForTenant++;
                }
            }

            $this->line('storefront='.$host.' homepage='.$this->status($home).' status='.$this->status($status)
                .' shop_info='.$this->status($info).' outcome='.$outcome);
        }

        if ($healthyForTenant > 0) {
            $summary['active_with_healthy_managed_host']++;
        } else {
            $summary['active_without_healthy_managed_host']++;
        }

        if ($healthyForTenant + $subscriptionClosedForTenant > 0) {
            $summary['active_with_verified_managed_host']++;
        } else {
            $summary['active_without_verified_managed_host']++;
        }
        if ($subscriptionClosedForTenant > 0) {
            if ($healthyForTenant === 0) {
                $summary['active_with_subscription_closed_only_managed_host']++;
            } else {
                // A concurrent entitlement transition across multiple aliases
                // must be retried, not reported as a consistent storefront.
                $summary['active_with_mixed_sale_policy_managed_hosts']++;
            }
        }
    }

    /**
     * @param  array{status: int|null, json: mixed, html: bool, error: string|null}  $home
     * @param  array{status: int|null, json: mixed, html: bool, error: string|null}  $status
     * @param  array{status: int|null, json: mixed, html: bool, error: string|null}  $info
     */
    private function storefrontOutcome(Tenant $tenant, string $host, array $home, array $status, array $info, bool $maintenance): string
    {
        $homeHealthy = $home['status'] === 200 && $home['html'];
        // Global maintenance is an expected non-selling state, not a healthy storefront pass.
        // Identity cannot be verified from maintenance middleware's 503 response.
        if ($maintenance && ($homeHealthy || $home['status'] === 503)
            && $this->maintenanceResponse($status) && $this->maintenanceResponse($info)) {
            return 'maintenance';
        }

        $statusData = is_array($status['json']) ? ($status['json']['data'] ?? null) : null;
        $infoData = is_array($info['json']) ? ($info['json']['data'] ?? null) : null;
        if (! $homeHealthy || $status['status'] !== 200 || $info['status'] !== 200
            || ! is_array($statusData) || ! is_array($infoData)
            || ! $this->matchesTenant($statusData, (string) $tenant->id)
            || ! $this->matchesTenant($infoData, (string) $tenant->id)
            || ($infoData['domain'] ?? null) !== $host) {
            return 'failed';
        }

        if (($statusData['status'] ?? null) === 'active' && ($infoData['status'] ?? null) === 'active'
            && ($statusData['open_for_sales'] ?? null) === true
            && ($infoData['open_for_sales'] ?? null) === true) {
            $fresh = Tenant::query()->find($tenant->id);
            if ($fresh !== null && $fresh->status === 'active' && app(TenantEntitlementService::class)->hasActive($fresh)) {
                return $maintenance ? 'maintenance' : 'healthy';
            }

            return 'failed';
        }

        // A valid but non-selling shop with an expired/missing plan is
        // reachable, not failed and not an open storefront pass. Verify
        // both responses and central entitlement; don't hide API failures
        // or an unexpected closure of a currently entitled shop.
        if (($statusData['status'] ?? null) === 'active' && ($infoData['status'] ?? null) === 'active'
            && ($statusData['open_for_sales'] ?? null) === false
            && ($infoData['open_for_sales'] ?? null) === false
            && ($statusData['notice']['code'] ?? null) === 'subscription_required'
            && ($infoData['notice']['code'] ?? null) === 'subscription_required') {
            $fresh = Tenant::query()->find($tenant->id);
            if ($fresh !== null && $fresh->status === 'active' && ! app(TenantEntitlementService::class)->hasActive($fresh)) {
                return 'subscription_closed';
            }
        }

        // A concurrent real suspension after discovery is expected, never a healthy/open pass.
        if (($statusData['status'] ?? null) === 'suspended' && ($infoData['status'] ?? null) === 'suspended'
            && ($statusData['open_for_sales'] ?? null) === false
            && Tenant::query()->whereKey($tenant->id)->value('status') === 'suspended') {
            return 'closed';
        }

        return 'failed';
    }

    /** @param  array<string, mixed>  $data */
    private function matchesTenant(array $data, string $id): bool
    {
        return ($data['tenant'] ?? null) === $id
            && ($data['tenant_id'] ?? null) === $id;
    }

    /** @param  array{status: int|null, json: mixed, html: bool, error: string|null}  $result */
    private function maintenanceResponse(array $result): bool
    {
        return $result['status'] === 503 && is_array($result['json'])
            && ($result['json']['code'] ?? null) === 'maintenance'
            && ($result['json']['scope'] ?? null) === 'storefront';
    }

    /** @return array{status: int|null, json: mixed, html: bool, error: string|null} */
    private function probe(HealthCheckHttp $http, string $host, string $path, ?string $tenantHost = null): array
    {
        if ((hrtime(true) / 1000000000) >= $this->deadline) {
            return ['status' => null, 'json' => null, 'html' => false, 'error' => 'deadline'];
        }

        return $http->get($host, $path, $tenantHost);
    }

    /** @param  array{status: int|null, json: mixed, html: bool, error: string|null}  $result */
    private function status(array $result): string
    {
        return $result['status'] === null ? ($result['error'] ?? 'failed') : (string) $result['status'];
    }
}
