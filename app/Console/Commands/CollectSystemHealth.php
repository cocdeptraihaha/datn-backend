<?php

namespace App\Console\Commands;

use App\Models\SystemHealthSnapshot;
use App\Services\Platform\SystemHealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CollectSystemHealth extends Command
{
    protected $signature = 'system-health:collect';

    protected $description = 'Collect the central system health snapshot for this minute';

    public function handle(SystemHealthService $health): int
    {
        // Also serialize manual CLI invocation with the scheduler. Repeated calls in
        // a successful minute are no-ops, but a failed transaction can retry.
        Cache::lock('platform:system-health:collect', 180)->get(function () use ($health): void {
            $minute = now()->startOfMinute();
            if (SystemHealthSnapshot::query()->where('created_at', '>=', $minute)
                ->where('created_at', '<', $minute->copy()->addMinute())->where('metrics->source', 'scheduler')->exists()) {
                return;
            }

            (new SystemHealthSnapshot)->getConnection()
                ->transaction(fn () => $health->collect());
        });

        return self::SUCCESS;
    }
}
