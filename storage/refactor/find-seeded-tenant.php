<?php

/**
 * Read-only: tìm tenant có dữ liệu để verify shape thật (decimal, boolean, ngày).
 */

echo "Tenant va so ban ghi (tenant nao cung chay duoc):".PHP_EOL;

foreach (App\Models\Tenant::query()->get() as $tenant) {
    $schema = 'tenant'.$tenant->id;
    $counts = [];
    foreach (['products', 'locations', 'orders', 'order_items', 'fulfillments', 'invoices', 'discounts'] as $table) {
        $exists = DB::selectOne(
            'select count(*) as c from information_schema.tables where table_schema = ? and table_name = ?',
            [$schema, $table],
        );
        if ((int) $exists->c === 0) {
            $counts[$table] = '-';
            continue;
        }
        $row = DB::selectOne("select count(*) as c from \"{$schema}\".\"{$table}\"");
        $counts[$table] = (int) $row->c;
    }

    echo sprintf("  %-24s %s".PHP_EOL, $tenant->id, json_encode($counts));
}
