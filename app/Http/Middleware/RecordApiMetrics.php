<?php

namespace App\Http\Middleware;

use App\Services\Platform\SystemProbe;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordApiMetrics
{
    public function __construct(private readonly SystemProbe $probe) {}

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = $next($request);
        $latency = (microtime(true) - $start) * 1000;

        $this->probe->recordApiSample($latency, $response->getStatusCode() >= 500);

        return $response;
    }
}
