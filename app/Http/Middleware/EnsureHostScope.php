<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHostScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $root = strtolower((string) config('tenancy.root_domain', 'localhost'));
        $platform = strtolower((string) config('tenancy.platform_domain', 'platform.localhost'));
        $api = strtolower(trim((string) config('tenancy.api_domain', '')));
        $apiHosts = $api !== '' ? [$api] : [];

        $allowed = match ($scope) {
            'admin' => array_values(array_unique([$root, '127.0.0.1', ...$apiHosts])),
            'platform' => array_values(array_unique([$platform, ...$apiHosts])),
            'auth' => array_values(array_unique([$root, '127.0.0.1', $platform, ...$apiHosts])),
            default => [],
        };

        abort_unless(in_array(strtolower($request->getHost()), $allowed, true), 404);

        return $next($request);
    }
}
