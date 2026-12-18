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

// Dùng thử hết hạn thì chuyển sang trả phí với hoá đơn pending; gói trả phí
// hết kỳ thì hết hiệu lực (không tự ghi nhận đã thanh toán).
Schedule::command('subscriptions:process')
    ->dailyAt('01:00')
    ->withoutOverlapping();

Schedule::command('announcements:publish-due')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('tenants:lift-expired-suspensions')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('metrics:aggregate-daily')
    ->dailyAt('00:15')
    ->withoutOverlapping();

Schedule::command('payments:expire-bank-hub')
    ->everyMinute()
    ->withoutOverlapping();
