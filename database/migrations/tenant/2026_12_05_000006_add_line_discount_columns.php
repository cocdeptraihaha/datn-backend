<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-line discount allocation, so a coupon can be audited line by line and
 * `sum(line_total) - sum(line_discount)` always equals the order totals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkout_quote_lines', function (Blueprint $table) {
            $table->bigInteger('discount_dong')->default(0)->after('line_total_dong');
            $table->bigInteger('line_net_dong')->default(0)->after('discount_dong');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->bigInteger('discount_dong')->default(0)->after('total');
            $table->bigInteger('line_net_dong')->default(0)->after('discount_dong');
        });
    }

    public function down(): void
    {
        Schema::table('checkout_quote_lines', function (Blueprint $table) {
            $table->dropColumn(['discount_dong', 'line_net_dong']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['discount_dong', 'line_net_dong']);
        });
    }
};
