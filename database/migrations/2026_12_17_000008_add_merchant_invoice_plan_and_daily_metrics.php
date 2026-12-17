<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'plan_id')) {
                $table->unsignedBigInteger('plan_id')->nullable()->index();
            }
            if (! Schema::hasColumn('coupons', 'billing_interval')) {
                $table->string('billing_interval', 20)->nullable();
            }
            if (! Schema::hasColumn('coupons', 'max_redemptions_per_tenant')) {
                $table->unsignedInteger('max_redemptions_per_tenant')->nullable();
            }
        });

        Schema::table('platform_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('platform_invoices', 'source_subscription_id')) {
                $table->unsignedBigInteger('source_subscription_id')->nullable()->index();
            }
            if (! Schema::hasColumn('platform_invoices', 'idempotency_key')) {
                $table->string('idempotency_key')->nullable()->unique();
            }
            if (! Schema::hasColumn('platform_invoices', 'kind')) {
                $table->string('kind', 20)->default('manual')->index();
            }
        });

        Schema::create('tenant_daily_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->date('metric_date');
            $table->unsignedInteger('orders_count')->default(0);
            $table->decimal('gmv', 14, 2)->default(0);
            $table->unsignedInteger('sandbox_paid_orders')->default(0);
            $table->decimal('sandbox_paid_amount', 14, 2)->default(0);
            $table->string('source_status', 20)->default('ok');
            $table->text('error')->nullable();
            $table->timestamp('aggregated_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'metric_date']);
            $table->index('metric_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_daily_metrics');

        Schema::table('platform_invoices', function (Blueprint $table) {
            foreach (['source_subscription_id', 'idempotency_key', 'kind'] as $column) {
                if (Schema::hasColumn('platform_invoices', $column)) {
                    if ($column === 'idempotency_key') {
                        $table->dropUnique(['idempotency_key']);
                    }
                    if ($column === 'source_subscription_id') {
                        $table->dropIndex(['source_subscription_id']);
                    }
                    if ($column === 'kind') {
                        $table->dropIndex(['kind']);
                    }
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('coupons', function (Blueprint $table) {
            if (Schema::hasColumn('coupons', 'plan_id')) {
                $table->dropColumn('plan_id');
            }
            if (Schema::hasColumn('coupons', 'billing_interval')) {
                $table->dropColumn('billing_interval');
            }
            if (Schema::hasColumn('coupons', 'max_redemptions_per_tenant')) {
                $table->dropColumn('max_redemptions_per_tenant');
            }
        });
    }
};
