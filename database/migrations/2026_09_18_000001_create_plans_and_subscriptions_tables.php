<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Thêm is_super_admin vào users
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'is_super_admin')) {
                $table->boolean('is_super_admin')->default(false)->after('password');
            }
        });

        // 2. Thêm status và features_override vào tenants
        Schema::table('tenants', function (Blueprint $table) {
            if (! Schema::hasColumn('tenants', 'status')) {
                $table->string('status')->default('active')->after('id');
            }
            if (! Schema::hasColumn('tenants', 'features_override')) {
                $table->json('features_override')->nullable()->after('status');
            }
        });

        // 3. Tạo bảng plans (Gói cước SaaS)
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->decimal('price', 14, 2)->default(0);
            $table->string('interval')->default('month'); // month, year
            $table->json('limits')->nullable(); // {"max_products": 50, "max_storage_mb": 500}
            $table->json('features')->nullable(); // ["custom_domain", "eav_advanced", "payment_gateways"]
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 4. Tạo bảng subscriptions
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('status')->default('active'); // active, trialing, past_due, cancelled, suspended
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');

        Schema::table('tenants', function (Blueprint $table) {
            if (Schema::hasColumn('tenants', 'features_override')) {
                $table->dropColumn('features_override');
            }
            if (Schema::hasColumn('tenants', 'status')) {
                $table->dropColumn('status');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'is_super_admin')) {
                $table->dropColumn('is_super_admin');
            }
        });
    }
};
