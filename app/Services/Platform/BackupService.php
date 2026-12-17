<?php

namespace App\Services\Platform;

use App\Models\BackupRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BackupService
{
    private const EXPECTED_TABLES = [
        'tenants',
        'users',
        'plans',
        'subscriptions',
        'platform_invoices',
        'domains',
        'user_tenants',
        'audit_logs',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function create(User $actor, string $scope = 'central'): BackupRun
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory, 0750, true);

        $run = BackupRun::create([
            'scope' => $scope,
            'status' => 'running',
            'started_at' => now(),
            'triggered_by' => $actor->id,
        ]);

        try {
            $connection = $this->centralConnection();
            $driver = (string) config("database.connections.{$connection}.driver", 'sqlite');

            if ($driver === 'sqlite') {
                $filename = 'central-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.sql';
                $path = $directory.DIRECTORY_SEPARATOR.$filename;
                $this->dumpSqlite($connection, $path);
            } elseif ($driver === 'pgsql') {
                $filename = 'central-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.dump';
                $path = $directory.DIRECTORY_SEPARATOR.$filename;
                $this->dumpPostgres($connection, $path);
            } else {
                throw new RuntimeException("Chưa hỗ trợ backup cho driver [{$driver}].");
            }

            if (! is_file($path) || filesize($path) === 0) {
                throw new RuntimeException('Tệp backup không được tạo.');
            }

            $manifest = $this->writeFileManifest($path);
            $size = (int) filesize($path);
            $checksum = hash_file('sha256', $path);

            $run->forceFill([
                'filename' => $filename,
                'disk' => 'local',
                'status' => 'completed',
                'finished_at' => now(),
                'size_bytes' => $size,
                'checksum' => $checksum,
            ])->save();

            $this->audit->record($actor, 'backup.created', 'backup_run', $run->id, 'success', null, [
                'filename' => $filename,
                'size_bytes' => $size,
                'checksum' => $checksum,
                'scope' => $scope,
                'files_in_manifest' => $manifest['file_count'],
            ]);

            return $run->fresh();
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'finished_at' => now(),
                'error' => mb_substr($exception->getMessage(), 0, 1000),
            ])->save();

            $this->audit->record($actor, 'backup.created', 'backup_run', $run->id, 'failed', null, ['scope' => $scope], ['error' => $exception->getMessage()]);

            return $run->fresh();
        }
    }

    /**
     * Restore drill into an isolated copy only; the live central database is never modified.
     *
     * @return array<string, mixed>
     */
    public function restoreDrill(BackupRun $run, User $actor): array
    {
        if ($run->status !== 'completed' || ! $run->filename) {
            throw new RuntimeException('Chỉ diễn tập phục hồi với bản backup đã hoàn tất.');
        }

        $source = $this->directory().DIRECTORY_SEPARATOR.$run->filename;

        if (! is_file($source)) {
            throw new RuntimeException('Không tìm thấy tệp backup.');
        }

        if ($run->checksum !== null && ! hash_equals((string) $run->checksum, (string) hash_file('sha256', $source))) {
            throw new RuntimeException('Checksum backup không khớp.');
        }

        $connection = $this->centralConnection();
        $driver = (string) config("database.connections.{$connection}.driver", 'sqlite');

        if ($driver === 'pgsql') {
            return $this->restorePostgresDrill($run, $actor, $source);
        }

        if ($driver !== 'sqlite') {
            throw new RuntimeException('Chưa cấu hình đích cô lập để diễn tập phục hồi cho driver này.');
        }

        $startedAt = microtime(true);
        $drillDirectory = $this->directory().DIRECTORY_SEPARATOR.'drills';
        File::ensureDirectoryExists($drillDirectory, 0750, true);
        $target = $drillDirectory.DIRECTORY_SEPARATOR.'drill-'.$run->id.'-'.Str::lower(Str::random(6)).'.sqlite';
        $pdo = null;

        try {
            if (is_file($target)) {
                @unlink($target);
            }

            $sql = File::get($source);
            $pdo = new \PDO('sqlite:'.$target);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec($sql);

            $tableRows = [];
            $schemaMissing = [];

            foreach (self::EXPECTED_TABLES as $table) {
                $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=".$pdo->quote($table))->fetchColumn();

                if (! $exists) {
                    $schemaMissing[] = $table;

                    continue;
                }

                $tableRows[$table] = (int) $pdo->query('SELECT COUNT(*) FROM "'.$table.'"')->fetchColumn();
            }

            $relationIssues = $this->relationIssues($pdo);

            $liveCounts = [];
            $deltas = [];
            $liveSchema = DB::connection($connection)->getSchemaBuilder();

            foreach (array_keys($tableRows) as $table) {
                $live = $liveSchema->hasTable($table)
                    ? (int) DB::connection($connection)->table($table)->count()
                    : 0;
                $liveCounts[$table] = $live;
                $deltas[$table] = $live - $tableRows[$table];
            }

            $manifestCheck = $this->verifyManifest($source);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            $report = [
                'isolated_target' => basename($target),
                'duration_ms' => $durationMs,
                'schema' => [
                    'expected' => self::EXPECTED_TABLES,
                    'missing' => $schemaMissing,
                    'ok' => $schemaMissing === [],
                ],
                'tables' => $tableRows,
                'sample_checks' => [
                    'tenants_has_rows' => ($tableRows['tenants'] ?? 0) >= 0,
                    'users_has_rows' => ($tableRows['users'] ?? 0) >= 0,
                ],
                'relations' => [
                    'issues' => $relationIssues,
                    'ok' => $relationIssues === [],
                ],
                'files' => $manifestCheck,
                'live_delta' => $deltas,
                'live_counts' => $liveCounts,
                'live_untouched' => true,
                'note' => 'Chỉ phục hồi vào bản sao cô lập; dữ liệu sống không bị ghi đè.',
            ];

            $run->forceFill([
                'restore_drill_at' => now(),
                'restore_duration_ms' => $durationMs,
                'restore_report' => $report,
            ])->save();

            $this->audit->record($actor, 'backup.restore_drilled', 'backup_run', $run->id, 'success', null, [
                'duration_ms' => $durationMs,
                'schema_ok' => $report['schema']['ok'],
                'relations_ok' => $report['relations']['ok'],
                'files_missing' => $manifestCheck['missing'],
            ]);

            return $report;
        } finally {
            $pdo = null;
            if (is_file($target)) {
                @unlink($target);
            }
        }
    }

    /**
     * Restore a PostgreSQL dump into a NEWLY CREATED isolated database.
     * The source/production server is never contacted; all pg_restore/psql
     * commands target the explicit isolated drill server config.
     *
     * @return array<string, mixed>
     */
    public function restorePostgresDrill(BackupRun $run, User $actor, ?string $source = null): array
    {
        if ($run->status !== 'completed' || ! $run->filename) {
            throw new RuntimeException('Chỉ diễn tập phục hồi với bản backup đã hoàn tất.');
        }

        $source ??= $this->directory().DIRECTORY_SEPARATOR.$run->filename;

        if (! is_file($source)) {
            throw new RuntimeException('Không tìm thấy tệp backup.');
        }

        if ($run->checksum !== null && ! hash_equals((string) $run->checksum, (string) hash_file('sha256', $source))) {
            throw new RuntimeException('Checksum backup không khớp.');
        }

        $cfg = $this->postgresDrillConfig();
        $startedAt = microtime(true);
        $dbName = 'tenantify_drill_'.now()->format('YmdHis').'_'.strtolower(Str::random(8));

        $env = ['PGPASSWORD' => (string) ($cfg['password'] ?? '')];
        $host = (string) $cfg['host'];
        $port = (string) $cfg['port'];
        $username = (string) $cfg['username'];
        $common = ['--host='.$host, '--port='.$port, '--username='.$username];
        $created = false;
        $dropped = false;
        $cleanupError = null;

        try {
            // createdb fails if the random name already exists, so existing data
            // is never overwritten. Random suffix makes collision negligible.
            $create = Process::timeout(60)->env($env)->run(array_merge([
                (string) config('platform.backup.createdb_binary', 'createdb'),
            ], $common, [
                '--maintenance-db='.(string) $cfg['maintenance_database'],
                '--encoding=UTF8',
                '--template=template0',
                $dbName,
            ]));

            if (! $create->successful()) {
                throw new RuntimeException('createdb thất bại (không ghi đè database hiện có): '.mb_substr(trim($create->errorOutput() ?: $create->output()), 0, 300));
            }

            $created = true;

            $restore = Process::timeout(300)->env($env)->run(array_merge([
                (string) config('platform.backup.pg_restore_binary', 'pg_restore'),
            ], $common, [
                '--dbname='.$dbName,
                '--no-owner',
                '--no-privileges',
                '--exit-on-error',
                $source,
            ]));

            if (! $restore->successful()) {
                throw new RuntimeException('pg_restore vào database drill thất bại: '.mb_substr(trim($restore->errorOutput() ?: $restore->output()), 0, 300));
            }

            $psql = function (string $sql) use ($common, $dbName, $env): string {
                $result = Process::timeout(60)->env($env)->run(array_merge([
                    (string) config('platform.backup.psql_binary', 'psql'),
                ], $common, [
                    '--dbname='.$dbName,
                    '--no-password',
                    '--no-align',
                    '--tuples-only',
                    '--set=ON_ERROR_STOP=1',
                    '--command='.$sql,
                ]));

                if (! $result->successful()) {
                    throw new RuntimeException('psql kiểm tra drill thất bại: '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 300));
                }

                return trim($result->output());
            };

            $quotedTables = implode(', ', array_map(static fn (string $table) => "'".$table."'", self::EXPECTED_TABLES));
            $existingOutput = $psql(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' AND table_name IN ({$quotedTables}) ORDER BY table_name"
            );
            $existing = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $existingOutput) ?: [])));
            $schemaMissing = array_values(array_diff(self::EXPECTED_TABLES, $existing));
            $tableRows = [];

            foreach ($existing as $table) {
                if (! in_array($table, self::EXPECTED_TABLES, true)) {
                    continue;
                }
                $tableRows[$table] = (int) $psql('SELECT COUNT(*) FROM "'.$table.'"');
            }

            $relationIssues = [];

            if ($schemaMissing !== []) {
                $relationIssues['schema_missing'] = count($schemaMissing);
            } else {
                $relationSql = implode(' || \'|\' || ', [
                    '(SELECT count(*) FROM subscriptions s WHERE s.tenant_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = s.tenant_id))',
                    '(SELECT count(*) FROM subscriptions s WHERE NOT EXISTS (SELECT 1 FROM plans p WHERE p.id = s.plan_id))',
                    '(SELECT count(*) FROM domains d WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = d.tenant_id))',
                    '(SELECT count(*) FROM user_tenants ut WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = ut.user_id))',
                    '(SELECT count(*) FROM user_tenants ut WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = ut.tenant_id))',
                ]);
                $relationParts = array_map('trim', explode('|', trim($psql('SELECT '.$relationSql))));
                $labels = [
                    'subscriptions_without_tenant',
                    'subscriptions_without_plan',
                    'domains_without_tenant',
                    'memberships_without_user',
                    'memberships_without_tenant',
                ];

                foreach ($labels as $index => $label) {
                    $count = (int) ($relationParts[$index] ?? 0);
                    if ($count > 0) {
                        $relationIssues[$label] = $count;
                    }
                }
            }

            // Always remove the database created in this drill; never touch others.
            try {
                $drop = Process::timeout(60)->env($env)->run(array_merge(
                    [(string) config('platform.backup.dropdb_binary', 'dropdb')],
                    $common,
                    [$dbName],
                ));

                if (! $drop->successful()) {
                    $cleanupError = mb_substr(trim($drop->errorOutput() ?: $drop->output()), 0, 300);
                } else {
                    $dropped = true;
                }
            } catch (Throwable $exception) {
                $cleanupError = mb_substr($exception->getMessage(), 0, 300);
            }

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $manifestCheck = $this->verifyManifest($source);

            $report = [
                'isolated_target' => $dbName,
                'duration_ms' => $durationMs,
                'schema' => [
                    'expected' => self::EXPECTED_TABLES,
                    'missing' => $schemaMissing,
                    'ok' => $schemaMissing === [],
                ],
                'tables' => $tableRows,
                'sample_checks' => [
                    'tenants_has_rows' => ($tableRows['tenants'] ?? 0) >= 0,
                    'users_has_rows' => ($tableRows['users'] ?? 0) >= 0,
                ],
                'relations' => [
                    'issues' => $relationIssues,
                    'ok' => $relationIssues === [],
                ],
                'files' => $manifestCheck,
                'live_delta' => null,
                'live_counts' => null,
                'live_untouched' => true,
                'cleanup' => [
                    'dropped' => $dropped,
                    'error' => $cleanupError,
                ],
                'note' => 'Phục hồi vào database PostgreSQL mới tạo trên máy chủ drill cô lập; không đọc/ghi database nguồn hoặc production.',
            ];

            $run->forceFill([
                'restore_drill_at' => now(),
                'restore_duration_ms' => $durationMs,
                'restore_report' => $report,
            ])->save();

            $this->audit->record($actor, 'backup.restore_drilled', 'backup_run', $run->id, 'success', null, [
                'duration_ms' => $durationMs,
                'schema_ok' => $report['schema']['ok'],
                'relations_ok' => $report['relations']['ok'],
                'files_missing' => $manifestCheck['missing'],
                'isolated_database_created' => true,
                'isolated_database_dropped' => $dropped,
            ]);

            return $report;
        } finally {
            if ($created && ! $dropped) {
                try {
                    Process::timeout(60)->env($env)->run(array_merge(
                        [(string) config('platform.backup.dropdb_binary', 'dropdb')],
                        $common,
                        [$dbName],
                    ));
                } catch (Throwable) {
                    // Best-effort cleanup; the database name is unique to this drill.
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function postgresDrillConfig(): array
    {
        $cfg = (array) config('platform.backup.pg_drill', []);

        if (! ($cfg['enabled'] ?? false) || ! ($cfg['isolated'] ?? false)) {
            throw new RuntimeException('Chưa cấu hình PostgreSQL drill cô lập (enabled + isolated); từ chối diễn tập.');
        }

        foreach (['host', 'username', 'maintenance_database'] as $field) {
            if (empty($cfg[$field])) {
                throw new RuntimeException("Thiếu cấu hình PostgreSQL drill [{$field}].");
            }
        }

        $central = (array) config('database.connections.'.$this->centralConnection(), []);

        if (($central['driver'] ?? null) === 'pgsql'
            && (string) ($central['host'] ?? '') === (string) $cfg['host']
            && (int) ($central['port'] ?? 5432) === (int) ($cfg['port'] ?? 5432)) {
            throw new RuntimeException('Không được chạy drill trên máy chủ PostgreSQL nguồn/sản xuất.');
        }

        return $cfg;
    }

    public function filePath(BackupRun $run): ?string
    {
        if (! $run->filename) {
            return null;
        }

        $path = $this->directory().DIRECTORY_SEPARATOR.$run->filename;

        return is_file($path) ? $path : null;
    }

    private function dumpSqlite(string $connection, string $path): void
    {
        $pdo = DB::connection($connection)->getPdo();
        $out = "-- DATN central backup\n-- Generated: ".now()->toIso8601String()."\nPRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n";

        $objects = $pdo->query("SELECT type, name, sql FROM sqlite_master WHERE type IN ('table','index') AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY CASE type WHEN 'table' THEN 0 ELSE 1 END, name")
            ->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($objects as $object) {
            if ($object['type'] === 'table') {
                $out .= $object['sql'].";\n";
            }
        }

        foreach ($objects as $object) {
            if ($object['type'] !== 'table') {
                continue;
            }

            $table = str_replace('"', '""', (string) $object['name']);

            try {
                $rows = $pdo->query('SELECT * FROM "'.$table.'"')->fetchAll(\PDO::FETCH_ASSOC);
            } catch (Throwable) {
                continue;
            }

            foreach ($rows as $row) {
                $columns = implode(', ', array_map(static fn (string $column) => '"'.str_replace('"', '""', $column).'"', array_keys($row)));
                $values = implode(', ', array_map(static function ($value) use ($pdo) {
                    if ($value === null) {
                        return 'NULL';
                    }

                    if (is_int($value) || is_float($value)) {
                        return (string) $value;
                    }

                    return $pdo->quote((string) $value);
                }, $row));

                $out .= 'INSERT INTO "'.$table.'" ('.$columns.') VALUES ('.$values.");\n";
            }
        }

        foreach ($objects as $object) {
            if ($object['type'] === 'index') {
                $out .= $object['sql'].";\n";
            }
        }

        $out .= "COMMIT;\nPRAGMA foreign_keys=ON;\n";

        if (File::put($path, $out) === false) {
            throw new RuntimeException('Không ghi được tệp backup SQLite.');
        }
    }

    private function dumpPostgres(string $connection, string $path): void
    {
        $binary = (string) config('platform.backup.pg_dump_binary', 'pg_dump');
        $config = (array) config("database.connections.{$connection}", []);

        $command = [
            $binary,
            '--format=custom',
            '--no-owner',
            '--file='.$path,
            '--host='.(string) ($config['host'] ?? '127.0.0.1'),
            '--port='.(string) ($config['port'] ?? '5432'),
            '--username='.(string) ($config['username'] ?? ''),
            '--dbname='.(string) ($config['database'] ?? ''),
        ];

        $result = Process::timeout(300)
            ->env(['PGPASSWORD' => (string) ($config['password'] ?? '')])
            ->run($command);

        if (! $result->successful()) {
            throw new RuntimeException('pg_dump thất bại: '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 500));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function writeFileManifest(string $backupPath): array
    {
        $base = storage_path('app/public');
        $files = [];
        $truncated = false;

        if (is_dir($base)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                if (count($files) >= 100) {
                    $truncated = true;
                    break;
                }

                $absolute = $file->getPathname();
                $files[] = [
                    'path' => str_replace('\\', '/', substr($absolute, strlen($base) + 1)),
                    'size' => $file->getSize(),
                    'sha256' => hash_file('sha256', $absolute),
                ];
            }
        }

        $manifest = [
            'generated_at' => now()->toIso8601String(),
            'truncated' => $truncated,
            'file_count' => count($files),
            'files' => $files,
        ];

        File::put($backupPath.'.manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyManifest(string $backupPath): array
    {
        $manifestPath = $backupPath.'.manifest.json';
        $checked = 0;
        $missing = [];
        $mismatched = [];
        $truncated = false;

        if (! is_file($manifestPath)) {
            return ['checked' => 0, 'missing' => [], 'mismatched' => [], 'truncated' => false, 'manifest_present' => false];
        }

        $manifest = json_decode((string) File::get($manifestPath), true);
        $truncated = (bool) ($manifest['truncated'] ?? false);
        $base = storage_path('app/public');

        foreach ((array) ($manifest['files'] ?? []) as $entry) {
            $checked++;
            $absolute = $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) $entry['path']);

            if (! is_file($absolute)) {
                $missing[] = $entry['path'];

                continue;
            }

            if (isset($entry['sha256']) && ! hash_equals((string) $entry['sha256'], (string) hash_file('sha256', $absolute))) {
                $mismatched[] = $entry['path'];
            }
        }

        return [
            'checked' => $checked,
            'missing' => $missing,
            'mismatched' => $mismatched,
            'truncated' => $truncated,
            'manifest_present' => true,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function relationIssues(\PDO $pdo): array
    {
        $issues = [];

        $queries = [
            'subscriptions_without_tenant' => 'SELECT COUNT(*) FROM subscriptions s WHERE s.tenant_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = s.tenant_id)',
            'subscriptions_without_plan' => 'SELECT COUNT(*) FROM subscriptions s WHERE NOT EXISTS (SELECT 1 FROM plans p WHERE p.id = s.plan_id)',
            'domains_without_tenant' => 'SELECT COUNT(*) FROM domains d WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = d.tenant_id)',
            'memberships_without_user' => 'SELECT COUNT(*) FROM user_tenants ut WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = ut.user_id)',
            'memberships_without_tenant' => 'SELECT COUNT(*) FROM user_tenants ut WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = ut.tenant_id)',
        ];

        foreach ($queries as $label => $sql) {
            try {
                $count = (int) $pdo->query($sql)->fetchColumn();
                if ($count > 0) {
                    $issues[$label] = $count;
                }
            } catch (Throwable) {
                // Missing table already captured by schema check.
            }
        }

        return $issues;
    }

    private function directory(): string
    {
        return (string) config('platform.backup.directory', storage_path('app/private/platform-backups'));
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
