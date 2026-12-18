<?php

return [
    'trial_days' => (int) env('SUBSCRIPTION_TRIAL_DAYS', 7),

    'default_plan_slug' => env('SUBSCRIPTION_DEFAULT_PLAN', 'starter'),

    'currency' => env('SUBSCRIPTION_CURRENCY', 'VND'),
];
