<?php

$rootDomain = trim((string) env('TENANCY_ROOT_DOMAIN', 'localhost'));
$originPatterns = [];

if ($rootDomain !== '' && $rootDomain !== 'localhost' && ! str_ends_with($rootDomain, '.localhost')) {
    $originPatterns[] = '#^https://[a-z0-9-]+\.'.preg_quote($rootDomain, '#').'$#i';
}

return [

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
