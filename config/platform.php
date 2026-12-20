<?php

return [
    'settings' => [
        'platform.name' => ['type' => 'string', 'default' => 'Tenantify', 'max' => 120, 'secret' => false],
        'platform.support_email' => ['type' => 'email', 'default' => 'support@tenantify.local', 'secret' => false],
        'platform.maintenance' => [
            'type' => 'maintenance',
            'default' => ['enabled' => false, 'scopes' => ['storefront', 'merchant_admin'], 'message' => 'Hệ thống đang bảo trì.'],
            'secret' => false,
        ],
        'platform.test_secret' => ['type' => 'string', 'default' => null, 'max' => 500, 'secret' => true],
    ],

    'support_access' => [
        'max_minutes' => 240,
        'default_minutes' => 30,
        'sensitive_prefixes' => [
            'admin/payments/sepay-bank-hub',
            'admin/staff',
        ],
    ],

    'health' => [
        'cache_key' => 'platform_health_api_samples',
        'sample_ttl' => 900,
        'thresholds' => [
            'cpu_percent' => 85,
            'memory_percent' => 90,
            'disk_percent' => 90,
            'queue_backlog' => 100,
            'error_rate_percent' => 5,
        ],
    ],

    'backup' => [
        'directory' => env('PLATFORM_BACKUP_DIR', storage_path('app/private/platform-backups')),
        'pg_dump_binary' => env('PLATFORM_PG_DUMP_BINARY', 'pg_dump'),
        'psql_binary' => env('PLATFORM_PSQL_BINARY', 'psql'),
        'pg_restore_binary' => env('PLATFORM_PG_RESTORE_BINARY', 'pg_restore'),
        'createdb_binary' => env('PLATFORM_CREATEDB_BINARY', 'createdb'),
        'dropdb_binary' => env('PLATFORM_DROPDB_BINARY', 'dropdb'),
        /*
         * PostgreSQL restore drill must target a separately provisioned isolated
         * server. Disabled by default; production hosts are never accepted.
         */
        'pg_drill' => [
            'enabled' => env('PLATFORM_BACKUP_PG_DRILL_ENABLED', false),
            'isolated' => env('PLATFORM_BACKUP_PG_DRILL_ISOLATED', false),
            'host' => env('PLATFORM_BACKUP_PG_DRILL_HOST'),
            'port' => (int) env('PLATFORM_BACKUP_PG_DRILL_PORT', 5432),
            'username' => env('PLATFORM_BACKUP_PG_DRILL_USERNAME'),
            'password' => env('PLATFORM_BACKUP_PG_DRILL_PASSWORD'),
            'maintenance_database' => env('PLATFORM_BACKUP_PG_DRILL_MAINTENANCE_DB', 'postgres'),
        ],
    ],

    'billing' => [
        'invoice_expiry_days' => (int) env('PLATFORM_INVOICE_EXPIRY_DAYS', 7),
        'bank_account_xid' => env('PLATFORM_SAAS_BANK_ACCOUNT_XID'),
        'vietqr' => [
            'base_url' => env('PLATFORM_VIETQR_BASE_URL', 'https://img.vietqr.io/image'),
            'template' => env('PLATFORM_VIETQR_TEMPLATE', 'compact2'),
            'bank_bin' => env('PLATFORM_SAAS_BANK_BIN'),
            'bank_name' => env('PLATFORM_SAAS_BANK_NAME'),
            'account_number' => env('PLATFORM_SAAS_BANK_ACCOUNT'),
            'account_holder' => env('PLATFORM_SAAS_BANK_HOLDER'),
        ],
    ],

    'domains' => [
        'txt_prefix' => '_tenantify-verify',
        'dns_check_timeout' => 5,
    ],
];
