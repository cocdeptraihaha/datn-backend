<?php

namespace App\Services\Platform;

use App\Support\HealthCheckDomains;
use Illuminate\Support\Facades\Http;
use Throwable;

final class HealthCheckHttp
{
    private const API_PATHS = [
        '/up',
        '/api/maintenance-status/storefront',
        '/api/maintenance-status/merchant_admin',
        '/api/admin/access-context',
        '/api/superadmin/access-context',
        '/api/storefront-status',
        '/api/shop-info',
    ];

    public function __construct(private readonly HealthCheckDns $dns) {}

    /**
     * Public, anonymous GETs only. HTTPS and the resolved public address are pinned.
     * Never return raw response bodies, transport exception messages or sensitive headers.
     *
     * @return array{status: int|null, json: mixed, html: bool, error: string|null}
     */
    public function get(string $host, string $path, ?string $tenantHost = null): array
    {
        $api = HealthCheckDomains::api();
        $isApi = $api !== null && $host === $api;
        $isStorefrontRoute = in_array($path, ['/api/storefront-status', '/api/shop-info'], true);

        if ((! $isApi && (! HealthCheckDomains::isManaged($host) || $path !== '/'))
            || ($isApi && ! in_array($path, self::API_PATHS, true))
            || ($isStorefrontRoute && (! $isApi || $tenantHost === null || ! HealthCheckDomains::isManaged($tenantHost)))
            || (! $isStorefrontRoute && $tenantHost !== null)) {
            return $this->failure('host_or_path_not_allowed');
        }

        if (! extension_loaded('curl') || ! function_exists('curl_init') || ! function_exists('curl_exec')) {
            return $this->failure('pinned_https_unavailable');
        }

        try {
            $addresses = $this->dns->addresses($host);
            if ($addresses === []) {
                return $this->failure('dns_no_ipv4_address');
            }

            // Fail closed even if a DNS response mixes public and special/private addresses.
            foreach ($addresses as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false
                    || (int) explode('.', $address, 2)[0] >= 224) {
                    return $this->failure('dns_non_global_address');
                }
            }

            $maxBytes = $path === '/' ? 4194304 : 65536;
            $headers = ['Accept' => $path === '/' ? 'text/html' : 'application/json', 'Accept-Encoding' => 'identity'];
            if ($tenantHost !== null) {
                $headers['X-Tenant-Host'] = $tenantHost;
            }

            $response = Http::withHeaders($headers)
                ->connectTimeout(2)
                ->timeout(5)
                ->withOptions($this->transportOptions($host, $addresses[0], $maxBytes))
                ->get('https://'.$host.$path);

            // No decompression of unexpected encoding, even if the server disregards identity.
            $encoding = strtolower(trim((string) $response->header('Content-Encoding')));
            if ($encoding !== '' && $encoding !== 'identity') {
                return $this->failure('unexpected_content_encoding');
            }
            if (strlen($response->body()) > $maxBytes) {
                return $this->failure('response_too_large');
            }

            return [
                'status' => $response->status(),
                'json' => $path !== '/' ? $response->json() : null,
                'html' => str_contains(strtolower((string) $response->header('Content-Type')), 'text/html'),
                'error' => null,
            ];
        } catch (Throwable) {
            return $this->failure('probe_transport_failed');
        }
    }

    /**
     * Keep transport options together so the pin, proxy bypass and limits cannot diverge.
     *
     * @return array<string, mixed>
     */
    private function transportOptions(string $host, string $address, int $maxBytes): array
    {
        return [
            'allow_redirects' => false,
            'protocols' => ['https'],
            'verify' => true,
            'idn_conversion' => false,
            'force_ip_resolve' => 'v4',
            'proxy' => ['no' => [$host]],
            'stream' => false,
            'decode_content' => false,
            'curl' => [
                CURLOPT_RESOLVE => [$host.':443:'.$address],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ],
            'progress' => static fn (int $size, int $downloaded): bool => $size > $maxBytes || $downloaded > $maxBytes,
        ];
    }

    /** @return array{status: null, json: null, html: false, error: string} */
    private function failure(string $reason): array
    {
        return ['status' => null, 'json' => null, 'html' => false, 'error' => $reason];
    }
}
