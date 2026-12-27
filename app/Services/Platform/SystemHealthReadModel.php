<?php

namespace App\Services\Platform;

use App\Models\SystemHealthSnapshot;

final class SystemHealthReadModel
{
    public const WINDOW_MINUTES = 30;

    /** @return array<string, mixed>|null */
    public function latest(): ?array
    {
        $latest = SystemHealthSnapshot::query()->whereNotNull('created_at')
            ->where('created_at', '<=', now())->orderByDesc('created_at')->orderByDesc('id')->first();

        return $latest?->metrics;
    }

    /** @return array<string, mixed> */
    public function dashboard(): array
    {
        $now = now();
        $start = $now->copy()->startOfMinute()->subMinutes(self::WINDOW_MINUTES - 1);
        // Both supported engines (Postgres/SQLite) store ISO-ordered timestamps. Index limits
        // the scan; group legacy on-demand samples down to the last record of each minute.
        $ids = SystemHealthSnapshot::query()->selectRaw('MAX(id)')
            ->whereBetween('created_at', [$start, $now])
            ->groupByRaw('substr(CAST(created_at AS VARCHAR), 1, 16)');

        $rows = SystemHealthSnapshot::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get();

        $newest = $rows->last();

        return [
            'latest' => $newest === null ? $this->latest() : $newest->metrics,
            'history' => $rows->map(static function (SystemHealthSnapshot $row): array {
                $metrics = $row->metrics['metrics'] ?? [];
                $api = $metrics['api'] ?? [];
                // Old payloads measured a mean only; their sample counts do not describe p95.
                $count = is_array($api) && array_key_exists('latency_p95_ms', $api) ? ($api['sample_count'] ?? null) : null;
                $count = is_numeric($count) ? max(0, (int) $count) : null;

                return [
                    'collected_at' => $row->created_at?->toIso8601String(),
                    'cpu_percent' => self::number($metrics['cpu']['value'] ?? null),
                    'memory_percent' => self::number($metrics['memory']['value'] ?? null),
                    'api_p95_ms' => $count > 0 ? self::number($metrics['api']['latency_p95_ms'] ?? null) : null,
                    'api_sample_count' => $count,
                ];
            })->values()->all(),
            'window_minutes' => self::WINDOW_MINUTES,
            'collected_every_seconds' => 60,
            'server_time' => $now->toIso8601String(),
        ];
    }

    private static function number(mixed $number): ?float
    {
        return is_numeric($number) && is_finite((float) $number) ? (float) $number : null;
    }
}
