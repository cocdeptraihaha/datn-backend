<?php

namespace App\Services\Platform;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemProbe
{
    public function cpuPercent(): ?float
    {
        if (! function_exists('sys_getloadavg')) {
            return null;
        }

        $load = @sys_getloadavg();

        if (! is_array($load)) {
            return null;
        }

        $cores = $this->cpuCores();

        if ($cores <= 0) {
            return null;
        }

        return round(min(100.0, ((float) $load[0] / $cores) * 100), 2);
    }

    public function memoryPercent(): ?float
    {
        $path = '/proc/meminfo';

        if (! is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if (! is_string($raw)) {
            return null;
        }

        if (! preg_match('/MemTotal:\s+(\d+)/', $raw, $total)
            || ! preg_match('/MemAvailable:\s+(\d+)/', $raw, $available)) {
            return null;
        }

        $totalKb = (float) $total[1];
        $availableKb = (float) $available[1];

        if ($totalKb <= 0) {
            return null;
        }

        return round((1 - ($availableKb / $totalKb)) * 100, 2);
    }

    /**
     * @return array{total_bytes: ?float, free_bytes: ?float, percent: ?float}
     */
    public function diskUsage(): array
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());

        if ($total === false || $free === false || $total <= 0) {
            return ['total_bytes' => null, 'free_bytes' => null, 'percent' => null];
        }

        return [
            'total_bytes' => (float) $total,
            'free_bytes' => (float) $free,
            'percent' => round((($total - $free) / $total) * 100, 2),
        ];
    }

    /**
     * @return array{ok: bool, latency_ms: ?float, error: ?string}
     */
    public function database(): array
    {
        $connection = (string) config('tenancy.database.central_connection', config('database.default'));

        try {
            $start = microtime(true);
            DB::connection($connection)->select('select 1');
            $latency = round((microtime(true) - $start) * 1000, 2);

            return ['ok' => true, 'latency_ms' => $latency, 'error' => null];
        } catch (Throwable $exception) {
            return ['ok' => false, 'latency_ms' => null, 'error' => mb_substr($exception->getMessage(), 0, 300)];
        }
    }

    /**
     * @return array{pending: ?int, failed: ?int}
     */
    public function queue(): array
    {
        $connection = (string) config('tenancy.database.central_connection', config('database.default'));

        try {
            $pending = null;
            $failed = null;

            if (Schema::connection($connection)->hasTable('jobs')) {
                $pending = (int) DB::connection($connection)->table('jobs')->whereNull('reserved_at')->count();
            }

            if (Schema::connection($connection)->hasTable('failed_jobs')) {
                $failed = (int) DB::connection($connection)->table('failed_jobs')->count();
            }

            return ['pending' => $pending, 'failed' => $failed];
        } catch (Throwable) {
            return ['pending' => null, 'failed' => null];
        }
    }

    public function uptimeSeconds(): ?int
    {
        try {
            $key = 'platform_health_boot_at';
            Cache::add($key, now()->timestamp, now()->addYears(1));
            $started = Cache::get($key);

            if (! is_numeric($started)) {
                return null;
            }

            return max(0, now()->timestamp - (int) $started);
        } catch (Throwable) {
            return null;
        }
    }

    private function cpuCores(): int
    {
        $env = (int) getenv('NUMBER_OF_PROCESSORS');

        if ($env > 0) {
            return $env;
        }

        if (is_readable('/proc/cpuinfo')) {
            $raw = @file_get_contents('/proc/cpuinfo');

            if (is_string($raw)) {
                return max(1, substr_count($raw, "\nprocessor"));
            }
        }

        return 1;
    }
}
