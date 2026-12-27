<?php

use App\Models\CustomerEmailOtp;
use App\Models\SystemHealthSnapshot;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tenant-pool:replenish')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('subscriptions:process')
    ->dailyAt('01:00')
    ->withoutOverlapping();

Schedule::command('announcements:publish-due')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('tenants:lift-expired-suspensions')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('system-health:collect')
    ->everyMinute()
    ->withoutOverlapping(3);

Schedule::command('metrics:aggregate-daily')
    ->dailyAt('00:15')
    ->withoutOverlapping();

Schedule::command('payments:expire-bank-hub')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [CustomerEmailOtp::class, SystemHealthSnapshot::class]])
    ->dailyAt('02:00')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping();
