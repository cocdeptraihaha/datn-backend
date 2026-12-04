<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A random nonce lets the raw bank-hub payment token be *derived* on demand
 * (HMAC with the app key) instead of being stored. The database keeps only the
 * nonce and the lookup hash, so an idempotent replay can return the same token
 * without the raw token ever being readable from the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->char('token_nonce', 64)->nullable()->after('token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->dropColumn('token_nonce');
        });
    }
};
