<?php

return [

    'name' => env('APP_NAME', 'Laravel'),

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'frontend_port' => env('FRONTEND_PORT', '3000'),

    // Comma-separated proxy IPs/CIDRs trusted for X-Forwarded-* headers, such as
    // the loopback cloudflared connector on the VPS. Empty keeps Laravel defaults.
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    'customer_otp_log' => env('CUSTOMER_OTP_LOG', false),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => 'UTC',

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
