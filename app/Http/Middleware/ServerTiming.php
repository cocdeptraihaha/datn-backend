<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Local-only profiling: exposes total request time, DB time and per-connection
 * query counts through the Server-Timing header.
 *
 *   Server-Timing: app;dur=1200;desc="7q central=2 tenant=5", db;dur=980
 */
class ServerTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local')) {
            return $next($request);
        }

        $startedAt = hrtime(true);
        $dbMs = 0.0;
        $queries = ['central' => 0, 'tenant' => 0, 'other' => 0];

        $details = [];

        DB::listen(function (QueryExecuted $query) use (&$dbMs, &$queries, &$details): void {
            $dbMs += $query->time;
            $connection = $query->connectionName ?? 'other';
            $queries[array_key_exists($connection, $queries) ? $connection : 'other']++;
            if (count($details) < 20) {
                $details[] = sprintf(
                    '%s:%.0fms %s',
                    $connection,
                    $query->time,
                    mb_substr(preg_replace('/\s+/', ' ', $query->sql), 0, 70),
                );
            }
        });

        $response = $next($request);

        $totalMs = (hrtime(true) - $startedAt) / 1_000_000;
        $queryCount = array_sum($queries);

        $response->headers->set(
            'Server-Timing',
            sprintf(
                'app;dur=%.0f;desc="%dq central=%d tenant=%d", db;dur=%.0f',
                $totalMs,
                $queryCount,
                $queries['central'],
                $queries['tenant'],
                $dbMs,
            ),
        );
        $response->headers->set('X-Debug-Queries', implode(' | ', $details));

        return $response;
    }
}
