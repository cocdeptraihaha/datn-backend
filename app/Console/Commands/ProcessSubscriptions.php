<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Console\Command;
use Throwable;

class ProcessSubscriptions extends Command
{
    protected $signature = 'subscriptions:process';

    protected $description = 'Đánh dấu gói dùng thử hoặc gói trả phí đã hết kỳ là hết hiệu lực';

    public function handle(SubscriptionService $subscriptions): int
    {
        $processed = 0;
        $failed = 0;

        Subscription::query()
            ->whereIn('status', [SubscriptionService::TRIALING, SubscriptionService::ACTIVE])
            ->eachById(function (Subscription $subscription) use ($subscriptions, &$processed, &$failed): void {
                try {
                    $subscriptions->advance($subscription);
                    $processed++;
                } catch (Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->warn("Không thể xử lý gói cước {$subscription->id}.");
                }
            });

        $this->info("Đã xử lý {$processed} gói cước.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
