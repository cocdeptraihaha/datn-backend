<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('title', 180);
            $table->string('page_type', 24);
            $table->jsonb('draft_data');
            $table->jsonb('published_data')->nullable();
            $table->unsignedInteger('draft_version')->default(1);
            $table->unsignedInteger('published_version')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_pages');
    }
};
