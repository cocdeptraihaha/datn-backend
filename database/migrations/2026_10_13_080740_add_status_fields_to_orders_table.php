<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('financial_status', ['pending', 'paid', 'refunded'])->default('pending');
            $table->enum('fulfillment_status', ['unfulfilled', 'shipped', 'returned', 'refused'])->default('unfulfilled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['financial_status', 'fulfillment_status']);
        });
    }
};
