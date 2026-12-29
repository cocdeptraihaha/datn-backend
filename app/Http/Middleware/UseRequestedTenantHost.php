<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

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

            // Storefront links are tied to the actual shop. Only the shared API
            // gateway may use the tenant header to select a different host.
            $incomingHost = strtolower($request->getHost());
            $apiHost = strtolower((string) (config('tenancy.api_domain') ?: 'api.'.$root));
            if ($request->is('api/refund-recipient-links/*') && $host !== $incomingHost
                && ! in_array($incomingHost, $central, true) && $incomingHost !== $apiHost) {
                return response()->json(['message' => 'Liên kết không còn hiệu lực.'], 404, ['Cache-Control' => 'private, no-store']);
            }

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
