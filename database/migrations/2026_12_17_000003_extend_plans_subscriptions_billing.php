<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            if (! Schema::hasColumn('plans', 'trial_days')) {
                $table->unsignedInteger('trial_days')->default(0)->after('interval');
            }
            if (! Schema::hasColumn('plans', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('subscriptions', 'request_key')) {
                $table->string('request_key')->nullable()->unique();
            }
            if (! Schema::hasColumn('subscriptions', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable();
            }
        });

        Schema::table('platform_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('platform_invoices', 'subscription_id')) {
                $table->unsignedBigInteger('subscription_id')->nullable()->index();
            }
            if (! Schema::hasColumn('platform_invoices', 'subtotal')) {
                $table->decimal('subtotal', 14, 2)->nullable();
            }
            if (! Schema::hasColumn('platform_invoices', 'discount_amount')) {
                $table->decimal('discount_amount', 14, 2)->default(0);
            }
            if (! Schema::hasColumn('platform_invoices', 'refunded_amount')) {
                $table->decimal('refunded_amount', 14, 2)->default(0);
            }
            if (! Schema::hasColumn('platform_invoices', 'currency')) {
                $table->string('currency', 10)->default('VND');
            }
            if (! Schema::hasColumn('platform_invoices', 'coupon_code')) {
                $table->string('coupon_code', 80)->nullable();
            }
            if (! Schema::hasColumn('platform_invoices', 'environment')) {
                $table->string('environment', 20)->default('sandbox');
            }
            if (! Schema::hasColumn('platform_invoices', 'renewed_at')) {
                $table->timestamp('renewed_at')->nullable();
            }
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('discount_type', 20)->default('percent');
            $table->decimal('value', 14, 2);
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('redeemed_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->string('tenant_id')->nullable();
            $table->unsignedBigInteger('platform_invoice_id')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('saas_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('platform_invoice_id')->nullable()->index();
            $table->unsignedBigInteger('subscription_id')->nullable()->index();
            $table->string('type', 20);
            $table->string('gateway', 40)->default('sepay_sandbox');
            $table->string('status', 20)->default('pending');
            $table->decimal('amount', 14, 2);
            $table->string('currency', 10)->default('VND');
            $table->string('external_id')->nullable();
            $table->string('idempotency_key')->nullable()->unique();
            $table->json('payload')->nullable();
            $table->string('environment', 20)->default('sandbox');
            $table->timestamps();
        });

        Schema::create('saas_gateway_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40);
            $table->string('event_id');
            $table->string('type', 60);
            $table->unsignedBigInteger('platform_invoice_id')->nullable();
            $table->json('payload')->nullable();
            $table->string('outcome', 40)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_gateway_events');
        Schema::dropIfExists('saas_transactions');
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');

        Schema::table('platform_invoices', function (Blueprint $table) {
            foreach (['subscription_id', 'subtotal', 'discount_amount', 'refunded_amount', 'currency', 'coupon_code', 'environment', 'renewed_at'] as $column) {
                if (Schema::hasColumn('platform_invoices', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            foreach (['request_key', 'cancelled_at'] as $column) {
                if (Schema::hasColumn('subscriptions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('plans', function (Blueprint $table) {
            if (Schema::hasColumn('plans', 'trial_days')) {
                $table->dropColumn('trial_days');
            }
            if (Schema::hasColumn('plans', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
