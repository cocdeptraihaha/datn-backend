<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Orders\BankHubPaymentExpiryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ExpireBankHubPayments extends Command
{
    protected $signature = 'payments:expire-bank-hub';

    protected $description = 'Hủy đơn chuyển khoản chờ thanh toán quá hạn và hoàn kho, voucher đúng một lần';

    public function handle(BankHubPaymentExpiryService $expiry): int
    {
        $expired = 0;
        $failed = 0;

        foreach (Tenant::query()->assigned()->orderBy('id')->get() as $tenant) {
            try {
                $expired += (int) $tenant->run(function () use ($expiry): int {
                    if (! Schema::hasTable('bank_hub_payments')
                        || ! Schema::hasColumn('bank_hub_payments', 'expires_at')) {
                        return 0;
                    }

                    return $expiry->expireDue();
                });
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("Không thể xử lý hết hạn thanh toán cho cửa hàng {$tenant->id}: {$exception->getMessage()}");
            }
        }

        $this->info("Đã hủy {$expired} đơn chờ thanh toán hết hạn (lỗi: {$failed}).");

        return self::SUCCESS;
    }
}
