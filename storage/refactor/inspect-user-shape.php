<?php

/**
 * Read-only: shape thật của User khi eager-load tenants.domains.
 */

$user = App\Models\User::query()->with(['tenants.domains'])->first();

if (! $user) {
    exit("Khong co user\n");
}

echo json_encode($user->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;

echo PHP_EOL.'hidden: '.json_encode($user->getHidden()).PHP_EOL;
echo 'appends: '.json_encode($user->getAppends()).PHP_EOL;
echo 'fillable attrs: '.json_encode(array_keys($user->getAttributes())).PHP_EOL;
