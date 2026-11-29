<?php

/**
 * Read-only: kiểm tra cột `data` của các tenant, xem có mất key phẳng nào không.
 */

foreach (App\Models\Tenant::query()->get() as $tenant) {
    $array = $tenant->toArray();
    $resource = App\Http\Resources\TenantResource::make($tenant)->resolve();

    $missing = array_values(array_diff(array_keys($array), array_keys($resource)));
    $extra = array_values(array_diff(array_keys($resource), array_keys($array)));

    echo sprintf(
        "%-22s data=%-6s missing=%-28s extra=%s".PHP_EOL,
        $tenant->id,
        $tenant->data === null ? 'null' : 'set',
        $missing === [] ? '-' : implode(',', $missing),
        $extra === [] ? '-' : implode(',', $extra),
    );
}
