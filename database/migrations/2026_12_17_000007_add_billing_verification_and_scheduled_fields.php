<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (! Schema::hasColumn('tenants', 'suspension_until')) {
                $table->timestamp('suspension_until')->nullable()->after('suspension_reason');
            }
        });

        Schema::table('platform_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('platform_invoices', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('paid_at');
            }
        });

        Schema::create('saas_payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('platform_invoice_id')->nullable()->index();
            $table->string('tenant_id')->nullable()->index();
            $table->string('provider', 40);
            $table->string('event_id')->nullable();
            $table->string('invoice_reference')->nullable();
            $table->string('issue', 60);
            $table->decimal('expected_amount', 14, 2)->nullable();
            $table->decimal('received_amount', 14, 2)->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_payment_reconciliations');

        Schema::table('platform_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('platform_invoices', 'expires_at')) {
                $table->dropColumn('expires_at');
            }
        });

        Schema::table('tenants', function (Blueprint $table) {
            if (Schema::hasColumn('tenants', 'suspension_until')) {
                $table->dropColumn('suspension_until');
            }
        });
    }
};
