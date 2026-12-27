<?php

namespace App\Services\Platform;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Bounded samples of completed requests. Store numbers only; never URLs or request data. */
final class ApiHealthSamples
{
    public const CAPACITY = 256;

    private const TTL_SECONDS = 180;

    // Finite keyspace, including on stores that delete expired entries lazily.
    private const RING_MINUTES = 8;

    public function record(float $latency, bool $error): void
    {
        if (! is_finite($latency) || $latency < 0) {
            return;
        }

        try {
            $minute = intdiv(now()->timestamp, 60);
            $key = $this->key($minute);
            // Avoid copying a growing array on every request. Redis allocates slots atomically;
            // add() below never overwrites a sample even on weaker counters (e.g. file cache).
            Cache::add($key.':sequence', 0, self::TTL_SECONDS);
            $slot = Cache::increment($key.':sequence');
            if (is_int($slot) && $slot >= 1 && $slot <= self::CAPACITY) {
                Cache::add($key.':'.$slot, [$minute, $latency, $error], self::TTL_SECONDS);
            }
        } catch (Throwable) {
            // Telemetry failures must never prevent serving an application request.
        }
    }

    /**
     * @return array{count:int, errors:int, latency_ms_total:float, latency_p95_ms:?float}
     */
    public function previousMinute(?CarbonInterface $asOf = null): array
    {
        $empty = ['count' => 0, 'errors' => 0, 'latency_ms_total' => 0.0, 'latency_p95_ms' => null];

        try {
            $minute = intdiv(($asOf ?? now())->timestamp, 60) - 1;
            $key = $this->key($minute);
            $end = min(self::CAPACITY, (int) Cache::get($key.':sequence', 0));
            if ($end <= 0) {
                return $empty;
            }

            $keys = array_map(static fn (int $n) => $key.':'.$n, range(1, $end));
            $times = [];
            $errors = 0;
            foreach (Cache::many($keys) as $entry) {
                if (! is_array($entry) || ($entry[0] ?? null) !== $minute || ! is_numeric($entry[1] ?? null) || ! is_bool($entry[2] ?? null)) {
                    continue;
                }
                $times[] = (float) $entry[1];
                $errors += (int) $entry[2];
            }

            if ($times === []) {
                return $empty;
            }
            sort($times, SORT_NUMERIC);
            $count = count($times);

            return [
                'count' => $count,
                'errors' => $errors,
                'latency_ms_total' => (float) array_sum($times),
                'latency_p95_ms' => round($times[(int) ceil(0.95 * $count) - 1], 2),
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    private function key(int $minute): string
    {
        return 'platform:health:api:v2:'.($minute % self::RING_MINUTES);
    }
}
