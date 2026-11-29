<?php

/**
 * Verify: tạo 1 review trong transaction rồi ROLLBACK, để buộc câu select
 * `customer:id,first_name,last_name` thực sự chạy trên PostgreSQL.
 */

$tenant = App\Models\Tenant::query()->find('pools5hugjcudxoc');
if (! $tenant) {
    exit("Khong co tenant\n");
}

$tenant->run(function () {
    $product = App\Models\Product::query()->first();
    $customer = App\Models\Customer::query()->first();

    if (! $product || ! $customer) {
        exit("Thieu product hoac customer. product={$product?->id} customer={$customer?->id}\n");
    }

    echo "product={$product->id} customer={$customer->id}".PHP_EOL;

    DB::beginTransaction();

    try {
        $review = App\Models\Review::create([
            'tenant_id' => tenant('id'),
            'product_id' => $product->id,
            'customer_id' => $customer->id,
            'rating' => 5,
            'comment' => 'Verify shape',
            'status' => 'approved',
        ]);
        echo "tao review id={$review->id} trong transaction".PHP_EOL;

        try {
            $json = app(App\Http\Controllers\Api\Tenant\TenantReviewController::class)
                ->index(Illuminate\Http\Request::create('/api/products/'.$product->id.'/reviews', 'GET'), (string) $product->id)
                ->getContent();
            echo 'STOREFRONT OK: '.substr($json, 0, 500).PHP_EOL;
        } catch (Throwable $e) {
            echo 'STOREFRONT LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
        }

        try {
            $json = app(App\Http\Controllers\Api\Tenant\TenantAdminReviewController::class)
                ->index(Illuminate\Http\Request::create('/api/admin/reviews', 'GET'))
                ->getContent();
            echo 'ADMIN OK: '.substr($json, 0, 500).PHP_EOL;
        } catch (Throwable $e) {
            echo 'ADMIN LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
        }
    } finally {
        DB::rollBack();
        echo PHP_EOL.'rollback xong'.PHP_EOL;
    }
});
