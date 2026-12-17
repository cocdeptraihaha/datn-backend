<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Console\Command;

class ProcessSubscriptions extends Command
{
    protected $signature = 'subscriptions:process';

    protected $description = 'Chuyển gói dùng thử sang trả phí (hoá đơn pending) và đánh dấu gói hết kỳ là hết hiệu lực';

    public function handle(SubscriptionService $subscriptions): int
    {
        $processed = 0;

        Subscription::query()
            ->whereIn('status', [SubscriptionService::TRIALING, SubscriptionService::ACTIVE])
            ->each(function (Subscription $subscription) use ($subscriptions, &$processed): void {
                $subscriptions->advance($subscription);
                $processed++;
            });

        $this->info("Đã xử lý {$processed} gói cước.");

        return self::SUCCESS;
    }
}
