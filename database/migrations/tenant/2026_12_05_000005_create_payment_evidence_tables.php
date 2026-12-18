<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('cod_collected_at')->nullable()->after('cancelled_at');
            $table->string('cod_collection_reference', 120)->nullable()->after('cod_collected_at');
            $table->bigInteger('cod_collected_dong')->nullable()->after('cod_collection_reference');
            $table->timestamp('cod_remitted_at')->nullable()->after('cod_collected_dong');
            $table->string('cod_remittance_reference', 120)->nullable()->after('cod_remitted_at');
            $table->bigInteger('cod_remitted_dong')->nullable()->after('cod_remittance_reference');
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('event_type', 40);
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->bigInteger('amount_dong');
            $table->string('evidence_type', 40)->nullable();
            $table->string('evidence_reference', 120)->nullable();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['order_id', 'event_type']);
        });

        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('source', 30);
            $table->string('issue', 40);
            $table->string('transaction_id', 100)->nullable();
            $table->string('transfer_code', 64)->nullable();
            $table->bigInteger('expected_dong')->nullable();
            $table->bigInteger('received_dong')->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->index(['status', 'issue']);
            $table->index('transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::dropIfExists('payment_events');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'cod_collected_at', 'cod_collection_reference', 'cod_collected_dong',
                'cod_remitted_at', 'cod_remittance_reference', 'cod_remitted_dong',
            ]);
        });
    }
};
