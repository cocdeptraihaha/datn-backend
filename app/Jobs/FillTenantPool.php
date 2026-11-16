<?php

namespace App\Jobs;

use App\Services\Tenant\TenantPoolService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class FillTenantPool implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return 'tenant-pool';
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-pool'))
                ->releaseAfter(60)
                ->expireAfter(3600),
        ];
    }

    public function handle(TenantPoolService $pool): void
    {
        while (true) {
            $target = $pool->targetCount();

            if ($pool->availableCount() >= $target) {
                return;
            }

            $pool->provisionOne();
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Tenant pool refill failed: '.$exception->getMessage());
    }
}
