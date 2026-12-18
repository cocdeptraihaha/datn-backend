<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('return_id')->nullable()->constrained('order_returns')->nullOnDelete();
            $table->bigInteger('amount_dong');
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->boolean('is_sandbox')->default(false);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('reference', 120)->nullable()->unique();
            $table->text('proof_note')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index('is_sandbox');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_refunds');
    }
};
