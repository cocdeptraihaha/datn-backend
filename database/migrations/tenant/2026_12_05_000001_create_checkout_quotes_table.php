<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Authoritative, expiring checkout quote.
 *
 * A quote is an immutable pricing snapshot for one tenant + cart session. The
 * raw token is only ever returned to the client; the row keeps its hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_quotes', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->char('session_hash', 64);
            $table->string('status', 20)->default('open'); // open, confirmed, expired
            $table->char('fingerprint', 64);
            $table->string('currency', 3)->default('VND');
            $table->bigInteger('subtotal_dong');
            $table->bigInteger('discount_dong')->default(0);
            $table->bigInteger('shipping_dong')->default(0);
            $table->bigInteger('tax_dong')->default(0);
            $table->bigInteger('grand_total_dong');
            $table->json('discount_snapshot')->nullable();
            $table->json('shipping_policy');
            $table->json('tax_profile');
            $table->json('payload');
            $table->timestamp('expires_at');
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamps();

            $table->index(['session_hash', 'status']);
            $table->index('expires_at');
        });

        Schema::create('checkout_quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('checkout_quotes')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('product_name');
            $table->string('sku', 64);
            $table->decimal('unit_price_decimal', 14, 2);
            $table->bigInteger('unit_price_dong');
            $table->integer('quantity');
            $table->bigInteger('line_cents');
            $table->bigInteger('line_total_dong');
            $table->smallInteger('rounding_adjustment_dong')->default(0);
            $table->boolean('legacy_fraction_present')->default(false);
            $table->json('options_snapshot')->nullable();
            $table->timestamps();

            $table->index('quote_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_quote_lines');
        Schema::dropIfExists('checkout_quotes');
    }
};
