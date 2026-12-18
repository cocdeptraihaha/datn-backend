<?php

return [
    'max' => (int) env('TENANT_POOL_MAX', 10),
    'min' => (int) env('TENANT_POOL_MIN', 3),

    'offpeak_start' => (int) env('TENANT_POOL_OFFPEAK_START', 1),
    'offpeak_end' => (int) env('TENANT_POOL_OFFPEAK_END', 5),
    'timezone' => env('TENANT_POOL_TIMEZONE', 'Asia/Ho_Chi_Minh'),

    'stale_minutes' => (int) env('TENANT_POOL_STALE_MINUTES', 60),

    'default_store_name' => env('TENANT_POOL_DEFAULT_NAME', 'Cửa hàng mẫu'),
];
