<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_pages', function (Blueprint $table) {
            $table->string('published_title', 180)->nullable()->after('title');
        });

        DB::table('site_pages')
            ->whereNotNull('published_data')
            ->whereNull('published_title')
            ->update(['published_title' => DB::raw('title')]);
    }

    public function down(): void
    {
        Schema::table('site_pages', function (Blueprint $table) {
            $table->dropColumn('published_title');
        });
    }
};
