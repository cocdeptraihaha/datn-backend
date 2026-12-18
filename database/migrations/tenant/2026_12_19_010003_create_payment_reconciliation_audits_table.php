<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reconciliation_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_reconciliation_id')->constrained('payment_reconciliations')->cascadeOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('action', 30)->default('updated');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->unsignedBigInteger('from_assignee_id')->nullable();
            $table->unsignedBigInteger('to_assignee_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_audits');
    }
};
