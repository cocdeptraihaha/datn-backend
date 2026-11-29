<?php

/**
 * Kiểm tra read-only: bảng `invoices` nằm ở schema nào trên PostgreSQL thật.
 */

$rows = DB::select(<<<'SQL'
    select table_schema, count(*) as cols
    from information_schema.tables
    where table_name = 'invoices' and table_schema not in ('pg_catalog', 'information_schema')
    group by table_schema
    order by table_schema
SQL);

echo "Schemas co bang 'invoices':".PHP_EOL;
foreach ($rows as $row) {
    echo "  - {$row->table_schema}".PHP_EOL;
}
if ($rows === []) {
    echo "  (khong co)".PHP_EOL;
}

echo PHP_EOL."Tenant dang co:".PHP_EOL;
foreach (App\Models\Tenant::query()->pluck('id') as $id) {
    echo "  - {$id}".PHP_EOL;
}

echo PHP_EOL."Schema cua tung tenant va co invoices hay khong:".PHP_EOL;
foreach (App\Models\Tenant::query()->get() as $tenant) {
    $schema = 'tenant'.$tenant->id;
    $exists = DB::selectOne(
        'select count(*) as c from information_schema.tables where table_schema = ? and table_name = ?',
        [$schema, 'invoices'],
    );
    $hasLocations = DB::selectOne(
        'select count(*) as c from information_schema.tables where table_schema = ? and table_name = ?',
        [$schema, 'locations'],
    );
    echo sprintf(
        "  %-24s schema=%-26s locations=%d invoices=%d".PHP_EOL,
        $tenant->id,
        $schema,
        (int) $hasLocations->c,
        (int) $exists->c,
    );
}
