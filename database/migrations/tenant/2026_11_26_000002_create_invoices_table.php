<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng `invoices` thuộc schema của từng tenant: App\Models\Invoice không
 * override getConnectionName(), nên nó luôn đọc trên connection tenant.
 *
 * Migration gốc (2026_10_12_174844_create_invoices_table.php) nằm ở thư mục
 * central nên bảng chỉ được tạo trong schema `public`; mọi tenant vì thế đều
 * thiếu bảng và /api/admin/invoices trả 500. Migration này tạo bảng trong
 * từng schema tenant qua `php artisan tenants:migrate`.
 *
 * Cấu trúc cột giữ khớp tuyệt đối với bản central (kể cả việc `order_id` là
 * unsignedBigInteger không khoá ngoại: InvoiceController chỉ validate
 * `required|integer`, thêm FK sẽ đổi hành vi của endpoint).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices')) {
            return;
        }

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('invoice_number')->unique();
            $table->decimal('total_amount', 15, 2);
            $table->decimal('vat_amount', 15, 2)->default(0);
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
