<?php

namespace App\Http\Middleware;

use App\Services\Platform\ApiHealthSamples;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordApiMetrics
{
    public function __construct(private readonly ApiHealthSamples $samples) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Viewers must not generate their own API latency samples by opening the dashboard.
        if ($request->is('api/superadmin/system-health', 'api/superadmin/system-health/*')) {
            return $next($request);
        }

        $start = microtime(true);
        $response = $next($request);
        $latency = (microtime(true) - $start) * 1000;

        $this->samples->record($latency, $response->getStatusCode() >= 500);

        return $response;
    }
}
