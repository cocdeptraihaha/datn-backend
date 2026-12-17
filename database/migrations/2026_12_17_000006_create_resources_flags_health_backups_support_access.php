<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_resource_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->unique();
            $table->json('limits')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('feature_flags', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('default_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tenant_feature_flag_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreignId('feature_flag_id')->constrained('feature_flags')->cascadeOnDelete();
            $table->boolean('enabled');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'feature_flag_id']);
        });

        Schema::create('system_health_snapshots', function (Blueprint $table) {
            $table->id();
            $table->json('metrics');
            $table->string('status', 20)->default('ok');
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('system_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('key')->index();
            $table->string('severity', 20)->default('warning');
            $table->string('message');
            $table->string('status', 20)->default('open')->index();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->json('context')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('filename')->nullable();
            $table->string('disk')->default('local');
            $table->string('scope')->default('central');
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('checksum', 80)->nullable();
            $table->unsignedBigInteger('triggered_by')->nullable();
            $table->timestamp('restore_drill_at')->nullable();
            $table->unsignedInteger('restore_duration_ms')->nullable();
            $table->json('restore_report')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('support_access_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('platform_user_id')->index();
            $table->string('tenant_id')->index();
            $table->text('reason');
            $table->boolean('read_only')->default(true);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->unsignedInteger('actions_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_access_sessions');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('system_alerts');
        Schema::dropIfExists('system_health_snapshots');
        Schema::dropIfExists('tenant_feature_flag_overrides');
        Schema::dropIfExists('feature_flags');
        Schema::dropIfExists('tenant_resource_overrides');
    }
};
