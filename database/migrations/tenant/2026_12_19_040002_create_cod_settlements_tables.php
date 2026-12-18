<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cod_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 120);
            $table->text('note')->nullable();
            $table->bigInteger('expected_dong');
            $table->bigInteger('received_dong');
            $table->bigInteger('difference_dong');
            $table->string('status', 20)->default('matched');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('reference');
        });

        Schema::create('cod_settlement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cod_settlement_id')->constrained('cod_settlements')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->bigInteger('expected_dong');
            $table->bigInteger('matched_dong')->default(0);
            $table->bigInteger('difference_dong')->default(0);
            $table->string('status', 20)->default('settled');
            $table->timestamps();

            $table->index(['cod_settlement_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cod_settlement_items');
        Schema::dropIfExists('cod_settlements');
    }
};
