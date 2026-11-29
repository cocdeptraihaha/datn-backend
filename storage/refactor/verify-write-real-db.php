<?php

/**
 * Verify shape thật trên PostgreSQL: tạo dữ liệu trong transaction rồi ROLLBACK.
 * Không để lại bản ghi nào.
 */

$tenant = App\Models\Tenant::query()->find('pools5hugjcudxoc');
if (! $tenant) {
    exit("Khong co tenant pools5hugjcudxoc\n");
}

$tenant->run(function () {
    echo 'schema: '.DB::connection()->getConfig('search_path').PHP_EOL;

    /** Chuẩn bị FormRequest giống cách Laravel resolve từ route. */
    $formRequest = function (string $class, string $uri, array $payload): object {
        $request = $class::create($uri, 'POST', $payload);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $request->setValidator(app('validator')->make($payload, $request->rules()));
        $request->validateResolved();

        return $request;
    };

    DB::beginTransaction();

    try {
        $locReq = $formRequest(App\Http\Requests\Tenant\StoreLocationRequest::class, '/api/admin/locations', [
            'name' => 'Kho Verify',
            'code' => 'VERIFY-'.uniqid(),
            'address' => '1 Test',
            'province_id' => 79,
            'is_default' => true,
            'is_active' => true,
        ]);
        $decoded = json_decode(
            app(App\Http\Controllers\Api\Tenant\LocationController::class)->store($locReq)->getContent(),
            true,
        );
        echo PHP_EOL.'--- POST /admin/locations'.PHP_EOL;
        echo 'top-level keys: '.implode(',', array_keys($decoded)).PHP_EOL;
        echo 'item keys: '.implode(',', array_keys($decoded['data'])).PHP_EOL;
        echo 'payload: '.json_encode($decoded['data'], JSON_UNESCAPED_UNICODE).PHP_EOL;

        $attrReq = $formRequest(App\Http\Requests\Tenant\StoreAttributeRequest::class, '/api/admin/attributes', [
            'name' => 'Kích cỡ',
            'code' => 'size-'.uniqid(),
            'type' => 'select',
        ]);
        $attrDecoded = json_decode(
            app(App\Http\Controllers\Api\Tenant\TenantAttributeController::class)->store($attrReq)->getContent(),
            true,
        );
        echo PHP_EOL.'--- POST /admin/attributes'.PHP_EOL;
        echo 'top-level keys: '.implode(',', array_keys($attrDecoded)).PHP_EOL;
        echo 'item keys: '.implode(',', array_keys($attrDecoded['data'])).PHP_EOL;
        echo 'values: '.json_encode($attrDecoded['data']['values']).PHP_EOL;

        $discReq = $formRequest(App\Http\Requests\Tenant\StoreDiscountRequest::class, '/api/admin/discounts', [
            'code' => 'VERIFY'.uniqid(),
            'type' => 'percentage',
            'value' => 12.5,
            'min_requirement' => 100,
            'usage_limit' => 5,
        ]);
        $discDecoded = json_decode(
            app(App\Http\Controllers\Api\Tenant\DiscountController::class)->store($discReq)->getContent(),
            true,
        );
        echo PHP_EOL.'--- POST /admin/discounts'.PHP_EOL;
        echo 'top-level keys: '.implode(',', array_keys($discDecoded)).PHP_EOL;
        echo 'item keys: '.implode(',', array_keys($discDecoded['data'])).PHP_EOL;
        echo 'value: '.gettype($discDecoded['data']['value']).' = '.var_export($discDecoded['data']['value'], true).PHP_EOL;
        echo 'min_requirement: '.gettype($discDecoded['data']['min_requirement']).' = '.var_export($discDecoded['data']['min_requirement'], true).PHP_EOL;
        echo 'start_date: '.var_export($discDecoded['data']['start_date'], true).PHP_EOL;

        $listDecoded = json_decode(
            app(App\Http\Controllers\Api\Tenant\LocationController::class)->index()->getContent(),
            true,
        );
        echo PHP_EOL.'--- GET /admin/locations'.PHP_EOL;
        echo 'top: '.implode(',', array_keys($listDecoded)).' count='.count($listDecoded['data']).PHP_EOL;

        $discListDecoded = json_decode(
            app(App\Http\Controllers\Api\Tenant\DiscountController::class)->index()->getContent(),
            true,
        );
        echo 'GET /admin/discounts top: '.implode(',', array_keys($discListDecoded)).' count='.count($discListDecoded['data']).PHP_EOL;
    } finally {
        DB::rollBack();
        echo PHP_EOL.'rollback xong, khong de lai ban ghi'.PHP_EOL;
    }
});
