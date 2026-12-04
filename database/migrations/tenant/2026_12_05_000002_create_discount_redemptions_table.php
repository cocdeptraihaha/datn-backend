<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One atomic redemption per (discount, order).
 *
 * The unique index is the concurrency guard: two simultaneous checkouts with a
 * single-use coupon cannot both insert a redemption row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discount_id')->constrained('discounts')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('code');
            $table->string('type', 20);
            $table->decimal('value', 10, 2);
            $table->bigInteger('amount_dong');
            $table->timestamps();

            $table->unique(['discount_id', 'order_id']);
            $table->index('discount_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_redemptions');
    }
};
