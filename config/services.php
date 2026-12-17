<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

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
        'gateway' => 'sepay_sandbox',
    ],

    'vnpay' => [
        'tmn_code' => env('VNP_TMN_CODE', ''),
        'hash_secret' => env('VNP_HASH_SECRET', ''),
        'url' => env('VNP_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'),
        'return_url' => env('VNP_RETURN_URL', 'http://localhost:3000/checkout/vnpay-return'),
    ],

];
