<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tenant-pool:replenish')
    ->everyMinute()
    ->withoutOverlapping();

// Dùng thử hết hạn thì chuyển sang trả phí; gói trả phí đến kỳ thì gia hạn
// và ghi nhận hoá đơn mô phỏng.
Schedule::command('subscriptions:process')
    ->dailyAt('01:00')
    ->withoutOverlapping();
