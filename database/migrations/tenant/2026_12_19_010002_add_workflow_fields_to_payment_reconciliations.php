<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_reconciliations', function (Blueprint $table) {
            $table->unsignedBigInteger('assignee_id')->nullable()->index();
            $table->text('reason')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_reconciliations', function (Blueprint $table) {
            $table->dropColumn(['assignee_id', 'reason', 'resolved_at', 'resolved_by']);
        });
    }
};
