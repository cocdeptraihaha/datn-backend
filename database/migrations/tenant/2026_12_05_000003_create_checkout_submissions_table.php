<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Submission identity for checkout.
 *
 * Unlike the HTTP cache, this binds one Idempotency-Key to exactly one
 * normalized payload + quote. Reusing the key with a different payload is
 * rejected instead of silently replaying (or creating) another order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_submissions', function (Blueprint $table) {
            $table->id();
            $table->char('scope_hash', 64)->unique();
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('quote_id')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('status', 20)->default('processing'); // processing, completed
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_submissions');
    }
};
