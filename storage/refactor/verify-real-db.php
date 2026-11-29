<?php

/**
 * Verify read-only: gọi controller thật qua container để xem JSON thật sinh ra
 * trên PostgreSQL (không phải SQLite in-memory của test suite).
 *
 * Chạy: php artisan tinker --execute="require 'storage/refactor/verify-real-db.php';"
 * hoặc: php storage/refactor/verify-real-db.php  (không có app bootstrap thì sẽ lỗi)
 *
 * Script này KHÔNG ghi vào DB.
 */

use App\Http\Controllers\Api\Tenant\FulfillmentController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\LocationController;
use App\Models\Tenant;
use Illuminate\Http\Request;

$tenant = Tenant::query()->where('id', 'lshop')->first();

if (! $tenant) {
    echo "Khong tim thay tenant lshop. Danh sach tenant:\n";
    echo Tenant::query()->pluck('id')->implode(', ').PHP_EOL;
    exit(1);
}

echo "tenant: {$tenant->id}".PHP_EOL;

$tenant->run(function () {
    echo 'schema: '.DB::connection()->getConfig('search_path').PHP_EOL;
    echo 'locations='.App\Models\Location::query()->count()
        .' fulfillments='.App\Models\Fulfillment::query()->count().PHP_EOL;

    $req = Request::create('/api/admin/locations', 'GET');

    $json = app(LocationController::class)->index()->getContent();
    $decoded = json_decode($json, true);
    echo PHP_EOL.'--- GET /admin/locations'.PHP_EOL;
    echo 'top-level keys: '.implode(',', array_keys($decoded)).PHP_EOL;
    echo 'data type: '.gettype($decoded['data'] ?? null).' count='.count($decoded['data'] ?? []).PHP_EOL;
    if (! empty($decoded['data'][0])) {
        echo 'item keys: '.implode(',', array_keys($decoded['data'][0])).PHP_EOL;
        echo 'item0: '.json_encode($decoded['data'][0], JSON_UNESCAPED_UNICODE).PHP_EOL;
    }

    try {
        $json = app(InvoiceController::class)->index()->getContent();
        $decoded = json_decode($json, true);
        echo PHP_EOL.'--- GET /admin/invoices'.PHP_EOL;
        echo 'top-level keys: '.implode(',', array_keys($decoded)).PHP_EOL;
        echo 'meta keys: '.implode(',', array_keys($decoded['meta'] ?? [])).PHP_EOL;
        echo 'meta: '.json_encode($decoded['meta'] ?? [], JSON_UNESCAPED_UNICODE).PHP_EOL;
        if (! empty($decoded['data'][0])) {
            echo 'item keys: '.implode(',', array_keys($decoded['data'][0])).PHP_EOL;
            echo 'item0: '.json_encode($decoded['data'][0], JSON_UNESCAPED_UNICODE).PHP_EOL;
        }
    } catch (Throwable $e) {
        echo PHP_EOL.'--- GET /admin/invoices'.PHP_EOL;
        echo 'LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
    }
});
