<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            // A nullable, unique idempotency marker for the refund obligation
            // created by cancellation. Ordinary/after-sale refunds stay null.
            $table->unsignedBigInteger('cancellation_order_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->dropUnique(['cancellation_order_id']);
            $table->dropColumn('cancellation_order_id');
        });
    }
};
