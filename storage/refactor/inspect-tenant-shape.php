<?php

/**
 * Read-only: hình dạng thật của Tenant/Plan/Subscription khi serialize.
 * Đây là chuẩn để TenantResource phải khớp.
 */

$tenant = App\Models\Tenant::query()
    ->with(['domains', 'users', 'activeSubscription.plan'])
    ->first();

if (! $tenant) {
    exit("Khong co tenant\n");
}

echo '=== Tenant::toArray()'.PHP_EOL;
echo json_encode($tenant->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;

echo PHP_EOL.'=== Plan (withCount subscriptions)'.PHP_EOL;
$plan = App\Models\Plan::query()->withCount('subscriptions')->first();
echo $plan
    ? json_encode($plan->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    : '(khong co plan)';
echo PHP_EOL;

echo PHP_EOL.'=== Tenant model co $hidden/$appends?'.PHP_EOL;
echo 'hidden: '.json_encode($tenant->getHidden()).PHP_EOL;
echo 'appends: '.json_encode($tenant->getAppends()).PHP_EOL;
