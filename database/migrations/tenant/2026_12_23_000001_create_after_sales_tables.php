<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('after_sale_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number', 32)->nullable()->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('type', 20);
            $table->string('status', 30)->default('pending');
            $table->string('reason_code', 40);
            $table->text('reason_note')->nullable();
            $table->string('amount_mode', 16)->nullable();
            $table->bigInteger('requested_amount_dong')->nullable();
            $table->bigInteger('approved_amount_dong')->nullable();
            $table->string('bank_name', 120)->nullable();
            $table->text('bank_account_number')->nullable();
            $table->text('bank_account_holder')->nullable();
            $table->json('shipping_address')->nullable();
            $table->json('return_address')->nullable();
            $table->string('return_carrier', 100)->nullable();
            $table->string('return_tracking_number', 120)->nullable();
            $table->string('replacement_carrier', 100)->nullable();
            $table->string('replacement_tracking_number', 120)->nullable();
            $table->string('hold_key', 80)->nullable();
            $table->text('inspection_note')->nullable();
            $table->unsignedBigInteger('inspected_by')->nullable();
            $table->timestamp('inspected_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('refund_id')->nullable()->index();
            $table->boolean('reconciliation_required')->default(false);
            $table->text('reconciliation_note')->nullable();
            $table->string('conversion_status', 16)->nullable();
            $table->bigInteger('conversion_proposed_amount_dong')->nullable();
            $table->text('conversion_note')->nullable();
            $table->unsignedBigInteger('conversion_proposed_by')->nullable();
            $table->timestamp('conversion_proposed_at')->nullable();
            $table->timestamp('conversion_responded_at')->nullable();
            $table->string('idempotency_key', 120);
            $table->string('payload_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'idempotency_key']);
            $table->index(['status', 'type']);
            $table->index('order_id');
        });

        Schema::create('after_sale_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('after_sale_request_id')->constrained('after_sale_requests')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('product_name');
            $table->string('variant_title')->nullable();
            $table->string('sku', 64)->default('');
            $table->integer('quantity');
            $table->bigInteger('line_paid_dong')->default(0);
            $table->unsignedBigInteger('replacement_variant_id')->nullable();
            $table->json('replacement_snapshot')->nullable();
            $table->integer('received_quantity')->nullable();
            $table->boolean('restock')->default(false);
            $table->integer('restocked_quantity')->nullable();
            $table->timestamps();

            $table->unique(['after_sale_request_id', 'order_item_id']);
            $table->index('replacement_variant_id');
        });

        Schema::create('after_sale_evidence', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('after_sale_request_id')->nullable()->index();
            $table->string('kind', 20);
            $table->string('disk', 50)->default('local');
            $table->string('path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('original_name', 255)->nullable();
            $table->string('uploaded_by_type', 20);
            $table->unsignedBigInteger('uploaded_by_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('after_sale_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('after_sale_request_id')->constrained('after_sale_requests')->cascadeOnDelete();
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event_type', 60);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['after_sale_request_id', 'id']);
        });

        Schema::create('after_sale_exchange_orders', function (Blueprint $table) {
            $table->id();
            $table->string('exchange_number', 32)->nullable()->unique();
            $table->unsignedBigInteger('after_sale_request_id')->unique();
            $table->foreignId('original_order_id')->constrained('orders')->cascadeOnDelete();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('customer_name');
            $table->string('customer_phone', 32);
            $table->string('customer_email')->nullable();
            $table->json('shipping_address');
            $table->json('items');
            $table->string('carrier', 100)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->string('status', 20)->default('shipped');
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('order_refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('after_sale_request_id')->nullable()->index();
            $table->unsignedBigInteger('transfer_receipt_evidence_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_refunds', function (Blueprint $table) {
            $table->dropColumn(['after_sale_request_id', 'transfer_receipt_evidence_id']);
        });

        Schema::dropIfExists('after_sale_exchange_orders');
        Schema::dropIfExists('after_sale_request_events');
        Schema::dropIfExists('after_sale_evidence');
        Schema::dropIfExists('after_sale_request_items');
        Schema::dropIfExists('after_sale_requests');
    }
};
