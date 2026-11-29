<?php

/**
 * Read-only: so sánh kiểu dữ liệu Postgres thật với kiểu SQLite trong test.
 * Dùng endpoint/or model CHƯA refactor để không phụ thuộc module nào.
 */

$tenant = App\Models\Tenant::query()->find('pools5hugjcudxoc');
if (! $tenant) {
    exit("Khong co tenant pools5hugjcudxoc\n");
}

$tenant->run(function () {
    echo 'schema: '.DB::connection()->getConfig('search_path').PHP_EOL;

    $order = App\Models\Order::query()->first();
    if (! $order) {
        exit("Khong co order\n");
    }

    $raw = DB::selectOne('select subtotal, grand_total, status, financial_status from orders where id = ?', [$order->id]);
    echo PHP_EOL.'--- RAW Postgres (khong qua cast)'.PHP_EOL;
    foreach ((array) $raw as $col => $val) {
        echo sprintf('  %-18s %-8s %s'.PHP_EOL, $col, gettype($val), var_export($val, true));
    }

    echo PHP_EOL.'--- Qua Eloquent cast (decimal:2)'.PHP_EOL;
    foreach (['subtotal', 'grand_total', 'shipping_total'] as $col) {
        echo sprintf('  %-18s %-8s %s'.PHP_EOL, $col, gettype($order->{$col}), var_export($order->{$col}, true));
    }

    echo PHP_EOL.'--- json_encode(model) — cai frontend thuc su nhan'.PHP_EOL;
    $json = json_decode($order->toJson(), true);
    foreach (['subtotal', 'grand_total', 'shipping_total', 'status'] as $col) {
        echo sprintf('  %-18s %-8s %s'.PHP_EOL, $col, gettype($json[$col]), var_export($json[$col], true));
    }

    $item = App\Models\OrderItem::query()->first();
    if ($item) {
        $itemJson = json_decode($item->toJson(), true);
        echo PHP_EOL.'--- OrderItem qua json_encode'.PHP_EOL;
        foreach (['price', 'total', 'quantity'] as $col) {
            echo sprintf('  %-18s %-8s %s'.PHP_EOL, $col, gettype($itemJson[$col]), var_export($itemJson[$col], true));
        }
    }
});
