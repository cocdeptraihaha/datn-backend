<?php

return [

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'sepay_bank_hub' => [
        'enabled' => env('SEPAY_BANK_HUB_ENABLED', false),
        'simulation_enabled' => env('SEPAY_BANK_HUB_SIMULATION_ENABLED', false),
        'client_id' => env('SEPAY_CLIENT_ID') ?: env('SEPAY_BANK_HUB_CLIENT_ID'),
        'client_secret' => env('SEPAY_CLIENT_SECRET') ?: env('SEPAY_BANK_HUB_CLIENT_SECRET'),
        'ipn_key' => env('SEPAY_BANK_HUB_IPN_KEY'),
    ],

    'sepay_saas' => [
        // Sandbox-only SaaS billing. Never enable real collection without an approved plan.
        'environment' => env('SEPAY_SAAS_ENVIRONMENT', 'sandbox'),
        'webhook_secret' => env('SEPAY_SAAS_WEBHOOK_SECRET'),
        'simulation_enabled' => env('SEPAY_SAAS_SIMULATION_ENABLED', false),
        'bank_account_xid' => env('PLATFORM_SAAS_BANK_ACCOUNT_XID'),
        'gateway' => 'sepay_sandbox',
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'timeout' => 15,
        'connect_timeout' => 5,
        // Hard global cap shared by every shop and endpoint (outbound Gemini calls per day).
        'daily_limit' => (int) env('GEMINI_DAILY_LIMIT', 100),
        // Per-store and per-actor API limits enforced before any outbound call.
        'storefront_per_minute' => 10,
        'admin_per_minute' => 20,
        'tenant_daily_limit' => (int) env('GEMINI_TENANT_DAILY_LIMIT', 30),
    ],

];
