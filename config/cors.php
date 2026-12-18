<?php

$rootDomain = trim((string) env('TENANCY_ROOT_DOMAIN', 'localhost'));
$originPatterns = [];

if ($rootDomain !== '' && $rootDomain !== 'localhost' && ! str_ends_with($rootDomain, '.localhost')) {
    $originPatterns[] = '#^https://[a-z0-9-]+\.'.preg_quote($rootDomain, '#').'$#i';
}

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | The browser calls the API origin from the frontend origin (root, platform
    | and tenant storefront hosts). Bearer tokens are used, so credentials are
    | not enabled. CORS_ALLOWED_ORIGINS accepts a comma-separated list; the
    | default keeps development permissive until production sets the list.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*')),
    ))),

    'allowed_origins_patterns' => $originPatterns,

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
