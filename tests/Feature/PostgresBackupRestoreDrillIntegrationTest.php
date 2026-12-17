<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Platform\BackupService;
use App\Services\Platform\QuotaService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class PostgresBackupRestoreDrillIntegrationTest extends TestCase
{
    private ?string $tempRoot = null;

    private ?string $pgBin = null;

    /** @var array<string, array<string, mixed>> */
    private array $clusters = [];

    private ?string $sourceConnection = null;

    private bool $booted = false;

    private ?array $originalConfig = null;

    protected function setUp(): void
    {
        if ($this->envValue('TENANTIFY_PG_RESTORE_DRILL') !== '1') {
            $this->markTestSkipped('Opt-in real PostgreSQL backup/restore drill: set TENANTIFY_PG_RESTORE_DRILL=1 to run disposable PostgreSQL 18 source/target clusters.');
        }

        parent::setUp();
        $this->booted = true;

        if (! app()->environment('testing')) {
            $this->markTestSkipped('Disposable PostgreSQL drill only runs with APP_ENV=testing.');
        }

        $this->sanitizeLibpqEnvironment();
        $this->originalConfig = [
            'database' => config('database'),
            'tenancy' => config('tenancy'),
            'platform.backup' => config('platform.backup'),
            'cache.default' => config('cache.default'),
            'queue.default' => config('queue.default'),
            'mail.default' => config('mail.default'),
            'session.driver' => config('session.driver'),
            'broadcasting.default' => config('broadcasting.default'),
        ];

        try {
            $this->prepareClusters();
            $this->configureSource();
            $this->artisanOrFail('migrate:fresh', ['--database' => $this->sourceConnection, '--force' => true], 'Central fresh migration');
            $this->seedSampleCentralRows();
        } catch (Throwable $exception) {
            $errors = $this->cleanup();
            $message = $exception->getMessage();
            if ($errors !== []) {
                $message .= ' Cleanup errors: '.implode('; ', $errors);
            }
            throw new RuntimeException($message, 0, $exception);
        }
    }

    protected function tearDown(): void
    {
        if (! $this->booted) {
            return;
        }

        $errors = $this->cleanup();
        try {
            parent::tearDown();
        } finally {
            $this->booted = false;
            if ($errors !== []) {
                throw new RuntimeException('Disposable PostgreSQL drill cleanup failed: '.implode('; ', $errors));
            }
        }
    }

    public function test_real_postgres_backup_and_isolated_restore_drill_on_disposable_pg18_clusters(): void
    {
        $source = $this->clusters['source'];
        $target = $this->clusters['target'];
        $actor = User::query()->where('email', 'drill-admin@example.test')->firstOrFail();

        $targetBefore = $this->databaseNames($target);

        $run = app(BackupService::class)->create($actor);
        $this->assertSame('completed', $run->status, (string) $run->error);
        $this->assertNotNull($run->checksum);
        $this->assertFileExists((string) app(BackupService::class)->filePath($run));

        $report = app(BackupService::class)->restoreDrill($run->fresh(), $actor);

        $this->assertTrue($report['schema']['ok']);
        $this->assertSame([], $report['schema']['missing']);
        $this->assertTrue($report['relations']['ok']);
        $this->assertSame([], $report['relations']['issues']);
        $this->assertTrue($report['cleanup']['dropped']);
        $this->assertNull($report['cleanup']['error']);
        $this->assertTrue($report['live_untouched']);
        $this->assertNull($report['live_delta']);
        $this->assertTrue($report['files']['manifest_present']);
        $this->assertSame([], $report['files']['missing']);
        $this->assertSame([], $report['files']['mismatched']);
        $this->assertStringStartsWith('tenantify_drill_', (string) $report['isolated_target']);

        $this->assertSame(1, $report['tables']['tenants']);
        $this->assertSame(1, $report['tables']['users']);
        $this->assertSame(1, $report['tables']['plans']);
        $this->assertSame(1, $report['tables']['subscriptions']);
        $this->assertSame(1, $report['tables']['domains']);
        $this->assertSame(1, $report['tables']['user_tenants']);
        $this->assertArrayHasKey('platform_invoices', $report['tables']);
        $this->assertArrayHasKey('audit_logs', $report['tables']);

        // Chỉ database mới được tạo rồi xóa trên cluster đích; dữ liệu nguồn còn nguyên.
        $this->assertSame($targetBefore, $this->databaseNames($target));
        $this->assertNotContains((string) $report['isolated_target'], $this->databaseNames($target));
        $this->assertSame(1, (int) DB::connection($this->sourceConnection)->table('tenants')->count());
        $this->assertSame(1, (int) DB::connection($this->sourceConnection)->table('subscriptions')->count());

        // Đo database_mb thật trên PostgreSQL với schema có ký tự đặc biệt (bind + format('%I.%I')).
        $conn = DB::connection($this->sourceConnection);
        $conn->statement('CREATE SCHEMA "Tenant Quota ""Weird"""');
        $conn->statement('CREATE TABLE "Tenant Quota ""Weird""".quota_probe (id serial primary key, payload text)');
        $conn->insert('INSERT INTO "Tenant Quota ""Weird""".quota_probe (payload) VALUES (?)', [str_repeat('x', 2048)]);
        $quota = app(QuotaService::class);
        $this->assertGreaterThan(0, $quota->measurePostgresSchemaBytes((string) $this->sourceConnection, 'Tenant Quota "Weird"'));
        $this->assertGreaterThan(0, $quota->measurePostgresSchemaBytes((string) $this->sourceConnection));

        // Chặn drill nếu cấu hình trỏ về chính cluster nguồn.
        config(['platform.backup.pg_drill.host' => '127.0.0.1', 'platform.backup.pg_drill.port' => $source['port']]);
        $this->expectException(RuntimeException::class);
        app(BackupService::class)->restorePostgresDrill($run->fresh(), $actor);
    }

    private function prepareClusters(): void
    {
        $temp = realpath(sys_get_temp_dir());
        if ($temp === false) {
            throw new RuntimeException('Could not resolve the system temporary directory.');
        }
        $this->pgBin = $this->resolvePgBin();
        $root = $temp.DIRECTORY_SEPARATOR.'datn-pg-drill-'.bin2hex(random_bytes(8));
        if (! mkdir($root, 0700)) {
            throw new RuntimeException('Could not create disposable drill root directory.');
        }
        $this->tempRoot = realpath($root) ?: $root;
        $this->assertOutsideRepository($this->tempRoot);

        foreach (['source', 'target'] as $label) {
            $this->clusters[$label] = $this->startCluster($label);
        }

        $source = $this->clusters['source'];
        $pdo = new PDO(
            sprintf('pgsql:host=127.0.0.1;port=%d;dbname=postgres;sslmode=disable;connect_timeout=10', $source['port']),
            (string) $source['username'],
            (string) $source['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec('CREATE DATABASE "'.$source['database'].'" TEMPLATE template0 ENCODING \'UTF8\'');
        $pdo = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function startCluster(string $label): array
    {
        $dir = $this->tempRoot.DIRECTORY_SEPARATOR.$label;
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('Could not create drone cluster dir.');
        }
        $dataDir = $dir.DIRECTORY_SEPARATOR.'data';
        $logFile = $dir.DIRECTORY_SEPARATOR.'postgres.log';
        $port = $this->reserveLoopbackPort();
        $username = 'drill_'.bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(16));
        $database = $label === 'source' ? 'tenantify_drill_source_'.bin2hex(random_bytes(4)) : 'postgres';
        $pwFile = $dir.DIRECTORY_SEPARATOR.'pwfile';
        file_put_contents($pwFile, $password);
        @chmod($pwFile, 0600);

        try {
            $result = $this->runProcess([
                $this->pgBinary('initdb'), '-D', $dataDir, '-U', $username,
                '--pwfile='.$pwFile, '--auth-host=scram-sha-256', '--auth-local=trust', '-E', 'UTF8', '--no-locale',
            ]);
        } finally {
            if (is_file($pwFile)) {
                @unlink($pwFile);
            }
        }
        if ($result['code'] !== 0) {
            throw new RuntimeException("initdb ({$label}) failed: ".$this->processOutput($result));
        }

        $result = $this->runProcess([
            $this->pgBinary('pg_ctl'), '-D', $dataDir, '-l', $logFile,
            '-o', '-p '.$port.' -h 127.0.0.1', '-w', '-t', '60', 'start',
        ]);
        if ($result['code'] !== 0) {
            throw new RuntimeException("pg_ctl start ({$label}) failed: ".$this->processOutput($result).$this->logTail($logFile));
        }

        $pdo = new PDO(
            sprintf('pgsql:host=127.0.0.1;port=%d;dbname=postgres;sslmode=disable;connect_timeout=10', $port),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $version = (int) $pdo->query("select current_setting('server_version_num')")->fetchColumn();
        if ($version < 180000 || $version >= 190000) {
            throw new RuntimeException("Expected PostgreSQL 18 ({$label}), got server_version_num ".$version);
        }
        if (! $this->samePath((string) $pdo->query("select current_setting('data_directory')")->fetchColumn(), $dataDir)) {
            throw new RuntimeException("Connected PostgreSQL data_directory is not the disposable {$label} cluster.");
        }
        $pdo = null;

        return [
            'label' => $label,
            'dir' => $dir,
            'data_dir' => $dataDir,
            'log_file' => $logFile,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'database' => $database,
            'started' => true,
        ];
    }

    private function configureSource(): void
    {
        $source = $this->clusters['source'];
        $target = $this->clusters['target'];
        $this->sourceConnection = 'tenantify_pg_drill_source_'.bin2hex(random_bytes(4));

        config([
            'database.connections.'.$this->sourceConnection => [
                'driver' => 'pgsql',
                'url' => null,
                'host' => '127.0.0.1',
                'port' => $source['port'],
                'database' => $source['database'],
                'username' => $source['username'],
                'password' => $source['password'],
                'charset' => 'utf8',
                'prefix' => '',
                'prefix_indexes' => true,
                'search_path' => 'public',
                'sslmode' => 'disable',
                'options' => [],
            ],
            'database.default' => $this->sourceConnection,
            'tenancy.database.central_connection' => $this->sourceConnection,
            'tenancy.database.template_tenant_connection' => $this->sourceConnection,
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'session.driver' => 'array',
            'broadcasting.default' => 'null',
        ]);

        $backup = $this->tempRoot.DIRECTORY_SEPARATOR.'backups';
        config([
            'platform.backup.directory' => $backup,
            'platform.backup.pg_dump_binary' => $this->pgBinary('pg_dump'),
            'platform.backup.psql_binary' => $this->pgBinary('psql'),
            'platform.backup.pg_restore_binary' => $this->pgBinary('pg_restore'),
            'platform.backup.createdb_binary' => $this->pgBinary('createdb'),
            'platform.backup.dropdb_binary' => $this->pgBinary('dropdb'),
            'platform.backup.pg_drill' => [
                'enabled' => true,
                'isolated' => true,
                'host' => '127.0.0.1',
                'port' => $target['port'],
                'username' => $target['username'],
                'password' => $target['password'],
                'maintenance_database' => 'postgres',
            ],
        ]);

        DB::purge($this->sourceConnection);
        DB::setDefaultConnection($this->sourceConnection);
    }

    private function seedSampleCentralRows(): void
    {
        $conn = DB::connection($this->sourceConnection);
        $now = now();

        $conn->table('users')->insert([
            'name' => 'Drill Admin',
            'email' => 'drill-admin@example.test',
            'password' => 'not-a-real-password',
            'is_super_admin' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $conn->table('users')->where('email', 'drill-admin@example.test')->value('id');
        $conn->table('plans')->insert([
            'name' => 'Drill Pro',
            'slug' => 'drill-pro',
            'price' => 200000,
            'interval' => 'month',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $planId = (int) $conn->table('plans')->where('slug', 'drill-pro')->value('id');
        $conn->table('tenants')->insert([
            'id' => 'drill-shop',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $conn->table('subscriptions')->insert([
            'tenant_id' => 'drill-shop',
            'plan_id' => $planId,
            'status' => 'active',
            'starts_at' => $now,
            'ends_at' => $now->copy()->addMonth(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $conn->table('domains')->insert([
            'domain' => 'drill-shop.localhost',
            'tenant_id' => 'drill-shop',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $conn->table('user_tenants')->insert([
            'user_id' => $userId,
            'tenant_id' => 'drill-shop',
            'role' => 'owner',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $cluster
     * @return array<int, string>
     */
    private function databaseNames(array $cluster): array
    {
        $pdo = new PDO(
            sprintf('pgsql:host=127.0.0.1;port=%d;dbname=postgres;sslmode=disable;connect_timeout=10', $cluster['port']),
            (string) $cluster['username'],
            (string) $cluster['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $names = $pdo->query("SELECT datname FROM pg_database WHERE datname NOT IN ('template0', 'template1') ORDER BY datname")->fetchAll(PDO::FETCH_COLUMN);
        $pdo = null;

        return array_map('strval', $names);
    }

    private function resolvePgBin(): string
    {
        $candidates = array_filter([
            $this->envValue('TENANTIFY_PG_RESTORE_DRILL_BIN'),
            $this->envValue('TENANTIFY_PG_ISOLATION_BIN'),
            PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files\\PostgreSQL\\18\\bin' : '/usr/lib/postgresql/18/bin',
        ]);
        foreach ($candidates as $candidate) {
            $bin = rtrim($candidate, '\\/');
            foreach (['', '.exe'] as $suffix) {
                if (is_file($bin.DIRECTORY_SEPARATOR.'initdb'.$suffix) && is_file($bin.DIRECTORY_SEPARATOR.'pg_ctl'.$suffix)) {
                    return $bin;
                }
            }
        }
        throw new RuntimeException('PostgreSQL 18 binaries not found. Set TENANTIFY_PG_RESTORE_DRILL_BIN.');
    }

    private function pgBinary(string $name): string
    {
        foreach ([$name, $name.'.exe'] as $candidate) {
            $path = (string) $this->pgBin.DIRECTORY_SEPARATOR.$candidate;
            if (is_file($path)) {
                return $path;
            }
        }
        throw new RuntimeException('PostgreSQL binary not found: '.$name);
    }

    private function reserveLoopbackPort(): int
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new RuntimeException('Could not reserve a free loopback port: '.$errstr);
        }
        $name = stream_socket_get_name($server, false);
        fclose($server);
        $port = is_string($name) && str_contains($name, ':') ? (int) substr($name, strrpos($name, ':') + 1) : 0;
        if ($port < 1024 || $port > 65535) {
            throw new RuntimeException('Reserved loopback port is invalid: '.$port);
        }

        return $port;
    }

    private function artisanOrFail(string $command, array $parameters, string $context): void
    {
        try {
            $exitCode = Artisan::call($command, $parameters);
        } catch (Throwable $exception) {
            throw new RuntimeException($context.' threw: '.$exception->getMessage(), 0, $exception);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException($context.' failed (exit '.$exitCode.'): '.trim(Artisan::output()));
        }
    }

    private function runProcess(array $command): array
    {
        $base = $this->tempRoot.DIRECTORY_SEPARATOR.'proc-'.bin2hex(random_bytes(4));
        $outFile = $base.'.out';
        $errFile = $base.'.err';
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            $this->tempRoot,
            $this->cleanProcessEnv(),
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start process: '.$command[0]);
        }
        fclose($pipes[0]);

        $exitCode = -1;
        $deadline = microtime(true) + 90;
        while (true) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                @unlink($outFile);
                @unlink($errFile);
                throw new RuntimeException('Process timed out: '.$command[0]);
            }
            usleep(50000);
        }
        $closed = proc_close($process);
        if ($exitCode < 0) {
            $exitCode = (int) $closed;
        }
        $stdout = is_file($outFile) ? (string) file_get_contents($outFile) : '';
        $stderr = is_file($errFile) ? (string) file_get_contents($errFile) : '';
        @unlink($outFile);
        @unlink($errFile);

        return ['code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function cleanProcessEnv(): array
    {
        $keys = PHP_OS_FAMILY === 'Windows'
            ? ['SystemRoot', 'SystemDrive', 'windir', 'ComSpec', 'PATH', 'PATHEXT', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'USERNAME']
            : ['PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL'];
        $environment = [];
        foreach ($keys as $key) {
            $value = getenv($key);
            if ($value !== false && $value !== '') {
                $environment[$key] = $value;
            }
        }

        return $environment;
    }

    private function sanitizeLibpqEnvironment(): void
    {
        $names = [
            'PGHOST', 'PGHOSTADDR', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD', 'PGPASSFILE',
            'PGSERVICE', 'PGSERVICEFILE', 'PGSSLMODE', 'PGSSLROOTCERT', 'PGSSLCERT', 'PGSSLKEY',
            'PGOPTIONS', 'PGCONNECT_TIMEOUT', 'PGCLIENTENCODING', 'PGAPPNAME', 'PGTZ', 'PGGEQO',
            'PGSYSCONFDIR', 'PGLOCALEDIR', 'PGCHANNELBINDING', 'PGGSSENCMODE', 'PGKRBSRVNAME', 'PGGSSLIB', 'PGREQUIRESSL',
        ];
        foreach ($names as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    private function cleanup(): array
    {
        $errors = [];
        $run = function (string $label, callable $callback, array &$errors): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $errors[] = $label.': '.$exception->getMessage();
            }
        };

        foreach (array_keys($this->clusters) as $label) {
            $run('stop '.$label, function () use ($label): void {
                $this->stopCluster($label);
            }, $errors);
        }
        $run('purge connections', function (): void {
            if ($this->sourceConnection !== null) {
                DB::purge($this->sourceConnection);
            }
        }, $errors);
        $run('restore config', function (): void {
            if ($this->originalConfig !== null) {
                $snapshot = $this->originalConfig;
                $this->originalConfig = null;
                config($snapshot);
                try {
                    DB::setDefaultConnection((string) config('database.default'));
                } catch (Throwable) {
                }
            }
        }, $errors);
        $run('remove temp dir', function (): void {
            $this->removeTempRoot();
        }, $errors);
        $this->sourceConnection = null;
        $this->clusters = [];

        return $errors;
    }

    private function stopCluster(string $label): void
    {
        $cluster = $this->clusters[$label] ?? null;
        if (! is_array($cluster) || ! ($cluster['started'] ?? false)) {
            return;
        }
        try {
            $pgCtl = $this->pgBinary('pg_ctl');
            $this->runProcess([$pgCtl, '-D', $cluster['data_dir'], '-m', 'fast', '-w', '-t', '60', 'stop']);
            $status = $this->runProcess([$pgCtl, '-D', $cluster['data_dir'], 'status']);
            if ($status['code'] === 0) {
                $this->runProcess([$pgCtl, '-D', $cluster['data_dir'], '-m', 'immediate', '-w', '-t', '15', 'stop']);
                $status = $this->runProcess([$pgCtl, '-D', $cluster['data_dir'], 'status']);
            }
            if ($status['code'] === 0) {
                throw new RuntimeException('Disposable PostgreSQL cluster is still running.'.$this->logTail((string) $cluster['log_file']));
            }
        } finally {
            $this->clusters[$label]['started'] = false;
        }
    }

    private function removeTempRoot(): void
    {
        if ($this->tempRoot === null) {
            return;
        }
        $dir = $this->tempRoot;
        $this->tempRoot = null;
        if (! is_dir($dir)) {
            return;
        }
        $resolved = realpath($dir);
        $temp = realpath(sys_get_temp_dir());
        if ($resolved === false || $temp === false || ! $this->pathIsWithin($resolved, $temp)) {
            throw new RuntimeException('Refusing to remove a drill directory outside the system temporary directory.');
        }
        $this->assertOutsideRepository($resolved);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($resolved);
    }

    private function assertOutsideRepository(string $path): void
    {
        foreach (array_filter([realpath(base_path()), realpath(base_path('..'))]) as $root) {
            if ($this->pathIsWithin($path, $root)) {
                throw new RuntimeException('Disposable PostgreSQL drill files must stay outside the repository.');
            }
        }
    }

    private function pathIsWithin(string $path, string $directory): bool
    {
        $normalizedPath = rtrim(strtolower(str_replace('\\', '/', $path)), '/').'/';
        $normalizedDirectory = rtrim(strtolower(str_replace('\\', '/', $directory)), '/').'/';

        return str_starts_with($normalizedPath, $normalizedDirectory);
    }

    private function samePath(string $first, string $second): bool
    {
        $normalize = fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', realpath($path) ?: $path)), '/');

        return $normalize($first) === $normalize($second);
    }

    private function processOutput(array $result): string
    {
        return trim($result['stdout']."\n".$result['stderr']);
    }

    private function logTail(string $logFile): string
    {
        if (! is_file($logFile)) {
            return '';
        }
        $content = (string) file_get_contents($logFile);

        return $content === '' ? '' : "\n".substr($content, -2000);
    }

    private function envValue(string $name): ?string
    {
        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
