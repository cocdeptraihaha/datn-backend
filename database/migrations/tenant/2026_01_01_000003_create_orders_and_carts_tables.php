<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Customers (Khách hàng của store)
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->index();
            $table->string('phone', 32)->index();
            $table->string('password')->nullable();
            $table->string('gender', 20)->nullable();
            $table->json('default_address')->nullable();
            $table->timestamps();
        });

        // 2. Carts (Giỏ hàng của khách)
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('session_id', 128)->nullable()->index();
            $table->timestamps();
        });

        // 3. Cart Items (Chi tiết giỏ hàng)
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity')->default(1);
            $table->timestamps();

            $table->unique(['cart_id', 'variant_id']);
        });

        // 4. Orders (Đơn hàng)
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 32)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 32);
            $table->string('customer_email')->nullable();
            $table->string('status', 30)->default('open'); // open, confirmed, completed, cancelled
            $table->string('financial_status', 30)->default('pending'); // pending, paid, refunded
            $table->string('fulfillment_status', 30)->default('unfulfilled'); // unfulfilled, fulfilled
            $table->string('payment_method', 50)->default('cod'); // cod, vnpay, banking
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_total', 14, 2)->default(0);
            $table->decimal('shipping_total', 14, 2)->default(0);
            $table->decimal('grand_total', 14, 2);
            $table->json('shipping_address');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // 5. Order Items (Snapshot sản phẩm lúc đặt hàng)
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('product_name');
            $table->string('variant_title')->nullable();
            $table->string('sku', 64);
            $table->decimal('price', 14, 2);
            $table->integer('quantity');
            $table->decimal('total', 14, 2);
            $table->json('options_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('customers');
    }
};
