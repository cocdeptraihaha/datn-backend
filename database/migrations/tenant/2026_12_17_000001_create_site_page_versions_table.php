<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Published snapshots for Puck site pages, so merchants can review and restore
 * an older published version into the draft. Additive to the existing
 * site_pages table; existing published rows are backfilled so their history
 * is available immediately after the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_page_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_page_id')->constrained('site_pages')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 180)->nullable();
            $table->jsonb('data');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['site_page_id', 'version']);
        });

        $this->backfillPublishedVersions();
    }

    public function down(): void
    {
        Schema::dropIfExists('site_page_versions');
    }

    private function backfillPublishedVersions(): void
    {
        if (! Schema::hasTable('site_pages') || ! Schema::hasTable('site_page_versions')) {
            return;
        }

        $now = now();

        DB::table('site_pages')
            ->whereNotNull('published_data')
            ->whereNotNull('published_version')
            ->orderBy('id')
            ->chunkById(100, function ($pages) use ($now): void {
                $rows = [];

                foreach ($pages as $page) {
                    $data = $page->published_data;

                    if (is_string($data)) {
                        $data = json_decode($data, true);
                    }

                    if (! is_array($data)) {
                        continue;
                    }

                    $rows[] = [
                        'site_page_id' => $page->id,
                        'version' => $page->published_version,
                        'title' => $page->published_title ?? $page->title,
                        'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                        'published_at' => $page->published_at,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('site_page_versions')->insertOrIgnore($rows);
                }
            });
    }
};
