<?php

/**
 * Read-only: verify shape envelope của superadmin trên PostgreSQL thật.
 */

$checks = [
    'tenants' => fn () => app(App\Http\Controllers\Api\SuperAdmin\SuperAdminTenantController::class)
        ->index(Illuminate\Http\Request::create('/api/superadmin/tenants', 'GET')),
    'plans' => fn () => app(App\Http\Controllers\Api\SuperAdmin\SuperAdminPlanController::class)->index(),
    'users' => fn () => app(App\Http\Controllers\Api\SuperAdmin\SuperAdminUserController::class)
        ->index(Illuminate\Http\Request::create('/api/superadmin/users', 'GET')),
    'dashboard' => fn () => app(App\Http\Controllers\Api\SuperAdmin\SuperAdminDashboardController::class)
        ->index(Illuminate\Http\Request::create('/api/superadmin/dashboard', 'GET')),
];

foreach ($checks as $name => $call) {
    try {
        $decoded = json_decode($call()->getContent(), true);
        echo "--- GET /api/superadmin/{$name}".PHP_EOL;
        echo '   top keys: '.implode(',', array_keys($decoded)).PHP_EOL;

        if (isset($decoded['meta'])) {
            echo '   meta keys: '.implode(',', array_keys($decoded['meta'])).PHP_EOL;
        }

        if (isset($decoded['data']) && array_is_list($decoded['data']) && $decoded['data'] !== []) {
            echo '   item0 keys: '.implode(',', array_keys($decoded['data'][0])).PHP_EOL;
            echo '   item0: '.substr(json_encode($decoded['data'][0], JSON_UNESCAPED_UNICODE), 0, 400).PHP_EOL;
        } elseif (isset($decoded['data'])) {
            echo '   data: '.substr(json_encode($decoded['data'], JSON_UNESCAPED_UNICODE), 0, 400).PHP_EOL;
        }
        echo PHP_EOL;
    } catch (Throwable $e) {
        echo "--- GET /api/superadmin/{$name}".PHP_EOL;
        echo '   LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL.PHP_EOL;
    }
}
