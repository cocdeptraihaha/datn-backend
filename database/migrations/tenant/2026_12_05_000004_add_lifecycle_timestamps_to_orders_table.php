<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lifecycle timestamps and pricing snapshot columns.
 *
 * Everything is additive and nullable: historical orders keep NULL and their
 * stored money is never rewritten, so legacy decimals stay honest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->unsignedBigInteger('checkout_quote_id')->nullable();
            $table->json('shipping_policy')->nullable();
            $table->json('tax_profile')->nullable();
            $table->json('discount_snapshot')->nullable();
            $table->json('pricing_snapshot')->nullable();
            $table->char('idempotency_key_hash', 64)->nullable();

            $table->index('confirmed_at');
            $table->index('completed_at');
            $table->index('idempotency_key_hash');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['confirmed_at']);
            $table->dropIndex(['completed_at']);
            $table->dropIndex(['idempotency_key_hash']);
            $table->dropColumn([
                'confirmed_at', 'completed_at', 'cancelled_at',
                'checkout_quote_id', 'shipping_policy', 'tax_profile',
                'discount_snapshot', 'pricing_snapshot', 'idempotency_key_hash',
            ]);
        });
    }
};
