<?php

namespace App\Console\Commands;

use App\Services\Platform\TenantMetricsService;
use Illuminate\Console\Command;

class AggregateTenantDailyMetrics extends Command
{
    protected $signature = 'metrics:aggregate-daily {--date= : Ngày YYYY-MM-DD cần tổng hợp (mặc định hôm qua)}';

    protected $description = 'Tổng hợp chỉ số đơn/GMV/sandbox paid theo từng shop cho một ngày';

    public function handle(TenantMetricsService $metrics): int
    {
        $date = (string) ($this->option('date') ?: now('Asia/Ho_Chi_Minh')->subDay()->toDateString());

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $this->error('Ngày không hợp lệ; dùng định dạng YYYY-MM-DD.');

            return self::FAILURE;
        }

        $result = $metrics->aggregateDay($date);

        $this->info(sprintf(
            'Đã tổng hợp ngày %s: %d/%d shop thành công, lỗi %d.',
            $result['date'],
            $result['tenants_ok'],
            $result['tenants_total'],
            $result['tenants_failed'],
        ));

        return self::SUCCESS;
    }
}
