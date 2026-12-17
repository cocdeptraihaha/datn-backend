<?php

namespace App\Services\Platform;

use App\Models\SystemAlert;
use App\Models\SystemHealthSnapshot;
use App\Models\User;

class SystemHealthService
{
    public function __construct(
        private readonly SystemProbe $probe,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function collect(?User $actor = null): array
    {
        $now = now()->toIso8601String();

        $cpu = $this->probe->cpuPercent();
        $memory = $this->probe->memoryPercent();
        $disk = $this->probe->diskUsage();
        $database = $this->probe->database();
        $queue = $this->probe->queue();
        $uptime = $this->probe->uptimeSeconds();
        $api = $this->probe->apiSamples();

        $apiLatency = $api['count'] > 0 ? round($api['latency_ms_total'] / $api['count'], 2) : null;
        $errorRate = $api['count'] > 0 ? round(($api['errors'] / $api['count']) * 100, 2) : null;

        $metrics = [
            'cpu' => [
                'value' => $cpu,
                'unit' => 'percent',
                'status' => $cpu === null ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
            'memory' => [
                'value' => $memory,
                'unit' => 'percent',
                'status' => $memory === null ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
            'disk' => [
                'value' => $disk['percent'],
                'free_bytes' => $disk['free_bytes'],
                'total_bytes' => $disk['total_bytes'],
                'unit' => 'percent',
                'status' => $disk['percent'] === null ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
            'database' => [
                'value' => $database['latency_ms'],
                'ok' => $database['ok'],
                'error' => $database['error'],
                'unit' => 'ms',
                'status' => $database['ok'] ? 'ok' : 'error',
                'updated_at' => $now,
            ],
            'queue' => [
                'pending' => $queue['pending'],
                'failed' => $queue['failed'],
                'status' => $queue['pending'] === null ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
            'uptime' => [
                'seconds' => $uptime,
                'status' => $uptime === null ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
            'api' => [
                'latency_ms' => $apiLatency,
                'error_rate_percent' => $errorRate,
                'sample_count' => $api['count'],
                'status' => $api['count'] === 0 ? 'missing' : 'ok',
                'updated_at' => $now,
            ],
        ];

        $thresholds = (array) config('platform.health.thresholds', []);
        $evaluations = [
            'cpu_high' => $cpu === null ? null : $cpu > (float) ($thresholds['cpu_percent'] ?? 85),
            'memory_high' => $memory === null ? null : $memory > (float) ($thresholds['memory_percent'] ?? 90),
            'disk_high' => $disk['percent'] === null ? null : $disk['percent'] > (float) ($thresholds['disk_percent'] ?? 90),
            'queue_backlog' => $queue['pending'] === null ? null : $queue['pending'] > (int) ($thresholds['queue_backlog'] ?? 100),
            'database_down' => $database['ok'] ? false : true,
            'error_rate_high' => $errorRate === null ? null : $errorRate > (float) ($thresholds['error_rate_percent'] ?? 5),
        ];

        $descriptions = [
            'cpu_high' => ['warning', 'CPU vượt ngưỡng', ['value' => $cpu, 'threshold' => $thresholds['cpu_percent'] ?? 85]],
            'memory_high' => ['warning', 'RAM vượt ngưỡng', ['value' => $memory, 'threshold' => $thresholds['memory_percent'] ?? 90]],
            'disk_high' => ['critical', 'Dung lượng đĩa vượt ngưỡng', ['value' => $disk['percent'], 'threshold' => $thresholds['disk_percent'] ?? 90]],
            'queue_backlog' => ['warning', 'Hàng đợi tồn đọng', ['value' => $queue['pending'], 'threshold' => $thresholds['queue_backlog'] ?? 100]],
            'database_down' => ['critical', 'Không kết nối được cơ sở dữ liệu', ['error' => $database['error']]],
            'error_rate_high' => ['warning', 'Tỷ lệ lỗi API vượt ngưỡng', ['value' => $errorRate, 'threshold' => $thresholds['error_rate_percent'] ?? 5]],
        ];

        $triggered = [];

        foreach ($evaluations as $key => $triggeredState) {
            if ($triggeredState === null) {
                continue;
            }

            $open = SystemAlert::query()->where('key', $key)->where('status', 'open')->first();

            if ($triggeredState) {
                $triggered[$key] = true;
                [$severity, $message, $context] = $descriptions[$key];

                if ($open !== null) {
                    $open->forceFill(['severity' => $severity, 'message' => $message, 'context' => $context])->save();
                } else {
                    SystemAlert::create([
                        'key' => $key,
                        'severity' => $severity,
                        'message' => $message,
                        'status' => 'open',
                        'first_seen_at' => now(),
                        'context' => $context,
                    ]);
                }
            } else {
                if ($open !== null) {
                    $open->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();
                }
            }
        }

        $openAlerts = SystemAlert::query()->where('status', 'open')->orderByDesc('id')->get();
        $resolved = SystemAlert::query()->where('status', 'resolved')->orderByDesc('resolved_at')->limit(10)->get();

        $status = 'ok';
        if (! $database['ok'] || $openAlerts->where('severity', 'critical')->isNotEmpty()) {
            $status = 'degraded';
        } elseif ($openAlerts->isNotEmpty()) {
            $status = 'warning';
        }

        $payload = [
            'status' => $status,
            'collected_at' => $now,
            'metrics' => $metrics,
            'alerts' => $openAlerts->map(fn (SystemAlert $alert) => $this->alertRow($alert))->all(),
            'resolved_alerts' => $resolved->map(fn (SystemAlert $alert) => $this->alertRow($alert))->all(),
            'missing_sources' => collect($metrics)
                ->filter(fn (array $metric) => ($metric['status'] ?? 'ok') === 'missing')
                ->keys()
                ->values()
                ->all(),
        ];

        SystemHealthSnapshot::create([
            'metrics' => $payload,
            'status' => $status,
            'created_at' => now(),
        ]);

        if ($actor !== null) {
            $this->audit->record($actor, 'system_health.checked', null, null, $status === 'ok' ? 'success' : 'failed', null, [
                'status' => $status,
                'open_alerts' => $openAlerts->pluck('key')->all(),
            ]);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function alertRow(SystemAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'key' => $alert->key,
            'severity' => $alert->severity,
            'message' => $alert->message,
            'status' => $alert->status,
            'first_seen_at' => $alert->first_seen_at?->toIso8601String(),
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
            'context' => $alert->context,
        ];
    }
}
