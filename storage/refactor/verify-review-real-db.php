<?php

/**
 * Read-only: gọi endpoint review thật trên PostgreSQL để xác nhận lỗi select
 * `customer:id,first_name,last_name`.
 */

$tenant = App\Models\Tenant::query()->find('pools5hugjcudxoc');
if (! $tenant) {
    exit("Khong co tenant\n");
}

$tenant->run(function () {
    $product = App\Models\Product::query()->first();
    if (! $product) {
        exit("Khong co product\n");
    }
    echo "product id={$product->id} slug={$product->slug}".PHP_EOL;

    try {
        $json = app(App\Http\Controllers\Api\Tenant\TenantReviewController::class)
            ->index(Illuminate\Http\Request::create('/api/products/'.$product->id.'/reviews', 'GET'), (string) $product->id)
            ->getContent();
        echo 'OK: '.substr($json, 0, 300).PHP_EOL;
    } catch (Throwable $e) {
        echo 'LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
    }

    try {
        $json = app(App\Http\Controllers\Api\Tenant\TenantAdminReviewController::class)
            ->index(Illuminate\Http\Request::create('/api/admin/reviews', 'GET'))
            ->getContent();
        echo 'ADMIN OK: '.substr($json, 0, 300).PHP_EOL;
    } catch (Throwable $e) {
        echo 'ADMIN LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
    }
});
