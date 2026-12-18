<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40)->default('sepay_bank_hub');
            $table->string('transaction_id', 100);
            $table->string('transfer_type', 20);
            $table->string('issue', 40)->nullable();
            $table->string('tenant_id', 255)->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->bigInteger('expected_dong')->nullable();
            $table->bigInteger('received_dong')->nullable();
            $table->string('received_account_last4', 4)->nullable();
            $table->boolean('account_matches_shop')->nullable();
            $table->string('transfer_code', 64)->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->timestamps();

            $table->unique(['provider', 'transaction_id']);
            $table->index(['tenant_id', 'issue']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_notifications');
    }
};
