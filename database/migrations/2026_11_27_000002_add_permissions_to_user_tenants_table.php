<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_tenants', function (Blueprint $table) {
            // NULL giữ nguyên hành vi cũ: quyền suy ra từ role trong config.
            // Mảng rỗng là phạm vi tường minh không có quyền, không được fallback.
            $table->json('permissions')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('user_tenants', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
