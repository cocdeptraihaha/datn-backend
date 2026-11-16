<?php

namespace App\Console\Commands;

use App\Models\SitePage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class VerifySitePageIsolation extends Command
{
    protected $signature = 'site-pages:verify-isolation';

    protected $description = 'Verify site_pages isolation across two temporary PostgreSQL tenant schemas';

    public function handle(): int
    {
        $base = config('database.connections.pgsql');

        if (($base['driver'] ?? null) !== 'pgsql') {
            $this->error('The pgsql connection is not configured.');

            return self::FAILURE;
        }

        $suffix = Str::lower(Str::random(8));
        $schemas = ['site_page_test_a_'.$suffix, 'site_page_test_b_'.$suffix];
        $connections = [];

        try {
            foreach ($schemas as $index => $schema) {
                DB::connection('pgsql')->statement('CREATE SCHEMA "'.$schema.'"');

                $connection = 'site_page_test_'.$index;
                config([
                    'database.connections.'.$connection => array_merge($base, [
                        'search_path' => $schema,
                    ]),
                ]);
                DB::purge($connection);

                $exitCode = Artisan::call('migrate', [
                    '--database' => $connection,
                    '--path' => 'database/migrations/tenant',
                    '--force' => true,
                ]);

                if ($exitCode !== self::SUCCESS) {
                    throw new \RuntimeException('Tenant migration failed for '.$schema.': '.Artisan::output());
                }

                $connections[$schema] = $connection;
                $this->line('Migrated '.$schema);
            }

            $pageA = SitePage::on($connections[$schemas[0]])->create($this->pagePayload('Tenant A'));
            $pageB = SitePage::on($connections[$schemas[1]])->create($this->pagePayload('Tenant B'));

            $this->assertIsolated($connections[$schemas[0]], 'Tenant A', 'Tenant B');
            $this->assertIsolated($connections[$schemas[1]], 'Tenant B', 'Tenant A');

            if (! Schema::connection($connections[$schemas[0]])->hasTable('site_pages')) {
                throw new \RuntimeException('site_pages table is missing in tenant A schema.');
            }

            $this->info('PASS: site_pages is isolated across two PostgreSQL tenant schemas.');
            $this->line('A='.$pageA->title.' B='.$pageB->title);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('FAIL: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            foreach ($connections as $connection) {
                DB::purge($connection);
            }

            foreach ($schemas as $schema) {
                try {
                    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
                } catch (Throwable $exception) {
                    $this->warn('Could not drop test schema '.$schema.': '.$exception->getMessage());
                }
            }
        }
    }

    private function pagePayload(string $title): array
    {
        $data = [
            'content' => [
                [
                    'type' => 'RichTextSection',
                    'props' => ['id' => 'block-1', 'title' => $title, 'content' => 'Isolation check'],
                ],
            ],
            'root' => ['props' => ['title' => $title]],
        ];

        return [
            'slug' => 'home',
            'title' => $title,
            'page_type' => 'home',
            'draft_data' => $data,
            'published_data' => $data,
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ];
    }

    private function assertIsolated(string $connection, string $ownTitle, string $otherTitle): void
    {
        if (SitePage::on($connection)->count() !== 1) {
            throw new \RuntimeException('Expected exactly one site page in '.$ownTitle.' schema.');
        }

        if (SitePage::on($connection)->where('title', $ownTitle)->doesntExist()) {
            throw new \RuntimeException('Own page is missing from '.$ownTitle.' schema.');
        }

        if (SitePage::on($connection)->where('title', $otherTitle)->exists()) {
            throw new \RuntimeException($otherTitle.' page leaked into '.$ownTitle.' schema.');
        }
    }
}
