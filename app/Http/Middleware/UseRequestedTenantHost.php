<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser talks to the API origin from the env (e.g. localhost:8000), so
 * the raw Host header is the central host. The SPA also sends the storefront
 * hostname it is running on; this middleware promotes that value into the Host
 * header for tenant routes so Stancl can resolve the tenant by domain.
 *
 * Only hosts under the configured root domain and never a central domain are
 * accepted. Unknown subdomains still fail tenant resolution (404) as before.
 */
class UseRequestedTenantHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $requested = $request->header('X-Tenant-Host');

        if (is_string($requested) && $requested !== '') {
            $host = strtolower(trim(explode(':', $requested)[0]));
            $root = strtolower((string) config('tenancy.root_domain', 'localhost'));
            $central = array_map(
                static fn ($domain) => strtolower((string) $domain),
                (array) config('tenancy.central_domains', []),
            );

            $isTenantSubdomain = $host !== '' && str_ends_with($host, '.'.$root);
            $isCentral = in_array($host, $central, true);
            $domainModel = (string) config('tenancy.domain_model');
            $isKnownTenant = $isTenantSubdomain && ! $isCentral && Cache::remember(
                'tenant_domain_exists:'.$host,
                now()->addMinutes(10),
                static fn (): bool => $domainModel !== '' && $domainModel::query()
                    ->where('domain', $host)
                    ->exists(),
            );

            if ($isKnownTenant && $host !== strtolower($request->getHost())) {
                $request->headers->set('Host', $host);
                $request->server->set('HTTP_HOST', $host);
                $request->server->set('SERVER_NAME', $host);
            }
        }

        return $next($request);
    }
}
