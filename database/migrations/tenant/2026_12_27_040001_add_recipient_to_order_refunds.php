<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            // Existing obligations remain in the original manual evidence workflow.
            $table->boolean('recipient_required')->default(false);
            $table->text('bank_name')->nullable();
            $table->text('bank_account_number')->nullable();
            $table->text('bank_account_holder')->nullable();
            $table->timestamp('recipient_submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->dropColumn(['recipient_required', 'bank_name', 'bank_account_number', 'bank_account_holder', 'recipient_submitted_at']);
        });
    }
};
