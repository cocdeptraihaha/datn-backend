<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->char('recipient_link_hash', 64)->nullable()->unique();
            $table->char('recipient_email_hash', 64)->nullable();
            $table->timestamp('recipient_link_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->dropUnique(['recipient_link_hash']);
        });
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->dropColumn(['recipient_link_hash', 'recipient_email_hash', 'recipient_link_expires_at']);
        });
    }
};
