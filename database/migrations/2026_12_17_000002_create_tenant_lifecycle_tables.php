<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (! Schema::hasColumn('tenants', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable();
            }
            if (! Schema::hasColumn('tenants', 'suspension_reason')) {
                $table->text('suspension_reason')->nullable();
            }
            if (! Schema::hasColumn('tenants', 'suspended_by')) {
                $table->unsignedBigInteger('suspended_by')->nullable();
            }
        });

        Schema::create('tenant_status_histories', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->index();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('tenant_domains', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->index();
            $table->string('domain')->unique();
            $table->string('kind', 20)->default('custom');
            $table->string('status', 20)->default('pending');
            $table->string('verification_token', 80)->nullable();
            $table->json('dns_checks')->nullable();
            $table->string('ssl_status', 20)->default('pending');
            $table->text('ssl_error')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ownership_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->index();
            $table->unsignedBigInteger('from_user_id');
            $table->unsignedBigInteger('to_user_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('impact')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ownership_transfers');
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('tenant_status_histories');

        Schema::table('tenants', function (Blueprint $table) {
            foreach (['suspended_at', 'suspension_reason', 'suspended_by'] as $column) {
                if (Schema::hasColumn('tenants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
