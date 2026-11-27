<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_hub_payments', function (Blueprint $table) {
            $table->foreignId('order_id')->primary()->constrained('orders')->cascadeOnDelete();
            $table->string('transfer_code', 40)->unique();
            $table->char('token_hash', 64)->unique();
            $table->uuid('account_xid');
            $table->string('bank_bin', 6);
            $table->string('bank_name');
            $table->string('account_number', 34);
            $table->string('account_holder');
            $table->unsignedBigInteger('amount_vnd');
            $table->string('transaction_id', 100)->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_hub_payments');
    }
};
