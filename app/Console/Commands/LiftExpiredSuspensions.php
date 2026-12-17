<?php

namespace App\Console\Commands;

use App\Services\Platform\TenantLifecycleService;
use Illuminate\Console\Command;

class LiftExpiredSuspensions extends Command
{
    protected $signature = 'tenants:lift-expired-suspensions';

    protected $description = 'Tự động mở lại các shop hết thời hạn tạm dừng';

    public function handle(TenantLifecycleService $lifecycle): int
    {
        $count = $lifecycle->liftExpiredSuspensions();

        $this->info("Đã tự động mở lại {$count} cửa hàng.");

        return self::SUCCESS;
    }
}
