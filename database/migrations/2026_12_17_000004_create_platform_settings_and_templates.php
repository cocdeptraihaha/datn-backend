<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_setting_histories', function (Blueprint $table) {
            $table->id();
            $table->string('key')->index();
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('puck_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('industry')->nullable()->index();
            $table->text('description')->nullable();
            $table->json('data');
            $table->string('status', 20)->default('draft')->index();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('required_plan_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('puck_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('puck_templates')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('data');
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['template_id', 'version']);
        });

        Schema::create('puck_components', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_premium')->default(false);
            $table->unsignedBigInteger('required_plan_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('puck_components');
        Schema::dropIfExists('puck_template_versions');
        Schema::dropIfExists('puck_templates');
        Schema::dropIfExists('platform_setting_histories');
        Schema::dropIfExists('platform_settings');
    }
};
