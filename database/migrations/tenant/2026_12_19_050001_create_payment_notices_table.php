<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('order_number', 32);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('recipient_type', 20); // customer, shop
            $table->string('event', 20); // paid, refunded
            $table->string('reference', 120);
            $table->bigInteger('amount_dong')->default(0);
            $table->string('title');
            $table->text('message');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->string('dedupe_key', 190)->unique();
            // One durable notice per paid order, and one per confirmed refund
            // ID; repeated deliveries of the same event are ignored.
            $table->index(['recipient_type', 'customer_id']);
            $table->index(['recipient_type', 'created_at']);
            $table->index(['order_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_notices');
    }
};
