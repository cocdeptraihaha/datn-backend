<?php

// Demo-only credentials are supplied via environment configuration or the command's hidden prompt.
// Refresh cached config in the isolated demo environment after changing its password settings.
return [
    'password' => env('DATN_DEMO_PASSWORD'),
    'fashion_password' => env('DATN_FASHION_PASSWORD'),
];
