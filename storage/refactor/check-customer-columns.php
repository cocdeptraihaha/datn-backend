<?php

/**
 * Read-only: cột thật của bảng customers trong schema tenant (PostgreSQL).
 */

foreach (['tenantlshop', 'tenantpools5hugjcudxoc'] as $schema) {
    echo "== {$schema}.customers".PHP_EOL;
    $cols = DB::select(
        'select column_name, data_type from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position',
        [$schema, 'customers'],
    );
    foreach ($cols as $c) {
        echo sprintf('   %-24s %s'.PHP_EOL, $c->column_name, $c->data_type);
    }
}

echo PHP_EOL."== Cac cot first_name/last_name co ton tai o dau khong".PHP_EOL;
$rows = DB::select(
    "select table_schema, table_name, column_name from information_schema.columns where column_name in ('first_name','last_name') and table_schema not in ('pg_catalog','information_schema') order by 1,2,3",
);
if ($rows === []) {
    echo '   (khong co o bat ky bang nao)'.PHP_EOL;
}
foreach ($rows as $r) {
    echo "   {$r->table_schema}.{$r->table_name}.{$r->column_name}".PHP_EOL;
}
