<?php

/**
 * Verify: /api/admin/invoices chạy được thật trên PostgreSQL sau khi migrate.
 * Tạo dữ liệu trong transaction rồi ROLLBACK — không để lại bản ghi.
 */

$tenant = App\Models\Tenant::query()->find('pools5hugjcudxoc');
if (! $tenant) {
    exit("Khong co tenant\n");
}

$tenant->run(function () {
    echo 'schema: '.DB::connection()->getConfig('search_path').PHP_EOL;
    echo 'co bang invoices: '.(Schema::hasTable('invoices') ? 'CO' : 'KHONG').PHP_EOL;

    DB::beginTransaction();

    try {
        $order = App\Models\Order::query()->first();
        echo 'order id: '.($order?->id ?? 'khong co').PHP_EOL;

        // 1. GET index
        $json = app(App\Http\Controllers\Api\Tenant\InvoiceController::class)
            ->index()
            ->getContent();
        $decoded = json_decode($json, true);
        echo PHP_EOL.'--- GET /admin/invoices'.PHP_EOL;
        echo 'top keys: '.implode(',', array_keys($decoded)).PHP_EOL;
        echo 'meta keys: '.implode(',', array_keys($decoded['meta'] ?? [])).PHP_EOL;
        echo 'meta: '.json_encode($decoded['meta'] ?? []).PHP_EOL;

        // 2. POST store
        $req = App\Http\Requests\Tenant\StoreInvoiceRequest::create('/api/admin/invoices', 'POST', [
            'order_id' => $order?->id ?? 1,
            'invoice_number' => 'INV-VERIFY-'.uniqid(),
            'total_amount' => 150000,
            'vat_amount' => 15000,
        ]);
        $req->setContainer(app());
        $req->setRedirector(app('redirect'));
        $req->setValidator(app('validator')->make($req->all(), $req->rules()));
        $req->validateResolved();

        $created = json_decode(
            app(App\Http\Controllers\Api\Tenant\InvoiceController::class)->store($req)->getContent(),
            true,
        );
        echo PHP_EOL.'--- POST /admin/invoices'.PHP_EOL;
        echo 'top keys: '.implode(',', array_keys($created)).PHP_EOL;
        echo 'item keys: '.implode(',', array_keys($created['data'])).PHP_EOL;
        echo 'payload: '.json_encode($created['data'], JSON_UNESCAPED_UNICODE).PHP_EOL;

        // 3. GET index lai de thay ban ghi
        $after = json_decode(
            app(App\Http\Controllers\Api\Tenant\InvoiceController::class)->index()->getContent(),
            true,
        );
        echo PHP_EOL.'GET lai: meta.total = '.json_encode($after['meta']['total']).PHP_EOL;
    } catch (Throwable $e) {
        echo PHP_EOL.'LOI: '.get_class($e).': '.$e->getMessage().PHP_EOL;
    } finally {
        DB::rollBack();
        echo PHP_EOL.'rollback xong'.PHP_EOL;
    }
});
