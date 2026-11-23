<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            // Gói cước thuộc về tài khoản: người dùng đăng ký trước khi có cửa
            // hàng, tenant_id được gắn vào khi cửa hàng đầu tiên được tạo.
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->string('tenant_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            // Giữ tenant_id nullable để không làm hỏng dữ liệu đã đăng ký
            // trước khi có cửa hàng.
        });
    }
};
