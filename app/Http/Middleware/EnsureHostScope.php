<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHostScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $root = (string) config('tenancy.root_domain', 'localhost');
        $platform = (string) config('tenancy.platform_domain', 'platform.localhost');

        $allowed = match ($scope) {
            'admin' => [$root, '127.0.0.1'],
            'platform' => [$platform],
            'auth' => [$root, '127.0.0.1', $platform],
            default => [],
        };

        abort_unless(in_array($request->getHost(), $allowed, true), 404);

        return $next($request);
    }
}
