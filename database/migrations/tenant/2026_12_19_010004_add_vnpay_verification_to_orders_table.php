<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('vnpay_transaction_id', 100)->nullable()->unique();
            $table->string('vnpay_response_code', 10)->nullable();
            $table->timestamp('vnpay_paid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['vnpay_transaction_id']);
            $table->dropColumn(['vnpay_transaction_id', 'vnpay_response_code', 'vnpay_paid_at']);
        });
    }
};
