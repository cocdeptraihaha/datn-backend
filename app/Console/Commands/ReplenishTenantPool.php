<?php

namespace App\Console\Commands;

use App\Jobs\FillTenantPool;
use App\Services\Tenant\TenantPoolService;
use Illuminate\Console\Command;

class ReplenishTenantPool extends Command
{
    protected $signature = 'tenant-pool:replenish';

    protected $description = 'Dispatch a refill of the pre-provisioned tenant pool when it is below target';

    public function handle(TenantPoolService $pool): int
    {
        $removed = $pool->removeStaleProvisioning();

        if ($removed > 0) {
            $this->info("Removed {$removed} stale provisioning tenant(s).");
        }

        $available = $pool->availableCount();
        $target = $pool->targetCount();

        if ($available >= $target) {
            $this->line("Tenant pool is at {$available}/{$target}; nothing to do.");

            return self::SUCCESS;
        }

        FillTenantPool::dispatch();

        $this->info("Dispatched tenant pool refill: {$available} available, target {$target}.");

        return self::SUCCESS;
    }
}
