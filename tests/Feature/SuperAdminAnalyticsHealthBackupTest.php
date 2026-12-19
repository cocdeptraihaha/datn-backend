<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\SystemAlert;
use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use App\Models\User;
use App\Services\Platform\BackupService;
use App\Services\Platform\SystemProbe;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SuperAdminAnalyticsHealthBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);
    }

    private function makeTenant(string $id, string $status = 'active', array $extra = []): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create(array_merge(['id' => $id, 'status' => $status], $extra)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function vietnamCalendarBoundaryProvider(): array
    {
        return [
            'UTC 16:59 is 23:59 in Vietnam on 2026-12-18' => ['2026-12-18 16:59:00'],
            'UTC 17:01 is 00:01 in Vietnam on 2026-12-19' => ['2026-12-18 17:01:00'],
        ];
    }

    #[DataProvider('vietnamCalendarBoundaryProvider')]
    public function test_analytics_kpis_export_formula_safety_and_commerce_partial_source(string $utcTime): void
    {
        $this->travelTo(Carbon::parse($utcTime, 'UTC'));
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $monthly = Plan::create(['name' => 'Monthly', 'slug' => 'monthly', 'price' => 240000, 'interval' => 'month']);
        $yearly = Plan::create(['name' => 'Yearly', 'slug' => 'yearly', 'price' => 120000, 'interval' => 'year']);

        $a = $this->makeTenant('ana-a', 'active', ['store_name' => 'Shop A']);
        $b = $this->makeTenant('ana-b', 'active', ['store_name' => 'Shop B']);
        $c = $this->makeTenant('ana-c', 'suspended', ['store_name' => '=HYPERLINK("http://evil.example")']);
        $d = $this->makeTenant('ana-d', 'suspended', ['store_name' => 'Shop D']);

        Subscription::create(['tenant_id' => $a->id, 'plan_id' => $monthly->id, 'status' => 'active', 'starts_at' => now()->subDays(5), 'ends_at' => now()->addDays(20)]);
        Subscription::create(['tenant_id' => $b->id, 'plan_id' => $yearly->id, 'status' => 'active', 'starts_at' => now()->subDays(5), 'ends_at' => now()->addDays(300)]);
        Subscription::create(['tenant_id' => $c->id, 'plan_id' => $monthly->id, 'status' => 'trialing', 'starts_at' => now()->subDays(10), 'ends_at' => now()->subDay(), 'trial_ends_at' => now()->subDay()]);

        PlatformInvoice::create([
            'tenant_id' => $a->id,
            'plan_id' => $monthly->id,
            'invoice_number' => 'ANA-INV-1',
            'amount' => 200000,
            'refunded_amount' => 50000,
            'status' => 'paid',
            'environment' => 'sandbox',
            'paid_at' => now()->subDay(),
        ]);

        SupportTicket::create(['tenant_id' => $a->id, 'subject' => 'Mở', 'status' => 'open', 'last_reply_at' => now()]);
        SupportTicket::create(['tenant_id' => $b->id, 'subject' => 'Đã xong', 'status' => 'closed', 'created_at' => now()->subHour(), 'resolved_at' => now()]);

        Sanctum::actingAs($superadmin);
        $from = now('Asia/Ho_Chi_Minh')->subDays(10)->toDateString();
        $to = now('Asia/Ho_Chi_Minh')->toDateString();
        $response = $this->getJson("http://platform.localhost/api/superadmin/analytics?from={$from}&to={$to}")
            ->assertOk();

        $response->assertJsonPath('data.kpis.tenants.total', 4);
        $response->assertJsonPath('data.kpis.tenants.active', 2);
        $response->assertJsonPath('data.kpis.tenants.suspended', 2);
        $response->assertJsonPath('data.kpis.subscriptions.mrr', 250000);
        $response->assertJsonPath('data.kpis.subscriptions.arr', 3000000);
        $response->assertJsonPath('data.kpis.subscriptions.arpu_per_paid_shop', 125000);
        $response->assertJsonPath('data.kpis.subscriptions.paid_shops', 2);
        $response->assertJsonPath('data.kpis.subscriptions.states.active_paid', 2);
        $response->assertJsonPath('data.kpis.saas_revenue.collected_net_in_period', 150000);
        $response->assertJsonPath('data.kpis.support.open_tickets', 1);
        $response->assertJsonPath('data.kpis.support.resolved_in_period', 1);
        $response->assertJsonPath('data.kpis.commerce.available', false);
        $response->assertJsonPath('data.kpis.commerce.partial', true);
        $this->assertContains('commerce (scheduled tenant daily metrics)', $response->json('data.partial_sources'));

        $this->getJson('http://platform.localhost/api/superadmin/analytics?from=not-a-date')->assertStatus(422);

        $export = $this->get('http://platform.localhost/api/superadmin/tenants/export?status=suspended')
            ->assertOk();
        $this->assertStringContainsString('text/csv', $export->headers->get('content-type'));
        $this->assertSame('false', $export->headers->get('x-export-partial'));
        $body = $export->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringContainsString('ana-c', $body);
        $this->assertStringContainsString('ana-d', $body);
        $this->assertStringNotContainsString('ana-a', $body);

        $viewer = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_viewer']);
        Sanctum::actingAs($viewer);
        $this->get('http://platform.localhost/api/superadmin/tenants/export')->assertOk();
    }

    public function test_system_health_alerts_appear_resolve_and_report_missing_sources(): void
    {
        $probe = new class extends SystemProbe
        {
            public ?float $cpu = 10.0;

            public ?float $memory = 20.0;

            public array $disk = ['total_bytes' => 1000.0, 'free_bytes' => 700.0, 'percent' => 30.0];

            public array $db = ['ok' => true, 'latency_ms' => 1.5, 'error' => null];

            public array $queue = ['pending' => 0, 'failed' => 0];

            public ?int $uptime = 120;

            public array $api = ['count' => 10, 'errors' => 0, 'latency_ms_total' => 500.0];

            public function cpuPercent(): ?float
            {
                return $this->cpu;
            }

            public function memoryPercent(): ?float
            {
                return $this->memory;
            }

            public function diskUsage(): array
            {
                return $this->disk;
            }

            public function database(): array
            {
                return $this->db;
            }

            public function queue(): array
            {
                return $this->queue;
            }

            public function uptimeSeconds(): ?int
            {
                return $this->uptime;
            }

            public function apiSamples(): array
            {
                return $this->api;
            }
        };
        $this->app->instance(SystemProbe::class, $probe);
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);

        $this->getJson('http://platform.localhost/api/superadmin/system-health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.metrics.cpu.status', 'ok')
            ->assertJsonPath('data.alerts', []);

        $probe->cpu = 95.0;
        $this->getJson('http://platform.localhost/api/superadmin/system-health')
            ->assertOk()
            ->assertJsonPath('data.status', 'warning')
            ->assertJsonPath('data.alerts.0.key', 'cpu_high');
        $this->assertSame(1, SystemAlert::query()->where('key', 'cpu_high')->where('status', 'open')->count());

        $probe->cpu = 10.0;
        $this->getJson('http://platform.localhost/api/superadmin/system-health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.alerts', [])
            ->assertJsonPath('data.resolved_alerts.0.key', 'cpu_high')
            ->assertJsonPath('data.resolved_alerts.0.status', 'resolved');
        $this->assertNotNull(SystemAlert::query()->where('key', 'cpu_high')->value('resolved_at'));

        $probe->memory = null;
        $this->getJson('http://platform.localhost/api/superadmin/system-health')
            ->assertOk()
            ->assertJsonPath('data.metrics.memory.status', 'missing')
            ->assertJsonPath('data.metrics.memory.value', null);
        $this->assertContains('memory', $this->getJson('http://platform.localhost/api/superadmin/system-health')->json('data.missing_sources'));

        $probe->db = ['ok' => false, 'latency_ms' => null, 'error' => 'connection refused'];
        $this->postJson('http://platform.localhost/api/superadmin/system-health/check')
            ->assertOk()
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.alerts.0.key', 'database_down')
            ->assertJsonPath('data.alerts.0.severity', 'critical');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system_health.checked', 'status' => 'failed']);
    }

    public function test_backup_creates_checksum_and_restore_drill_runs_only_in_isolated_copy(): void
    {
        $directory = storage_path('app/private/test-backups-'.bin2hex(random_bytes(4)));
        config(['platform.backup.directory' => $directory]);
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $this->makeTenant('backup-before');
        Sanctum::actingAs($superadmin);

        try {
            $created = $this->postJson('http://platform.localhost/api/superadmin/backups', [])
                ->assertCreated()
                ->assertJsonPath('data.status', 'completed');
            $runId = $created->json('data.id');
            $this->assertNotNull($created->json('data.checksum'));
            $this->assertGreaterThan(0, $created->json('data.size_bytes'));

            $this->makeTenant('backup-after');

            $drill = $this->postJson("http://platform.localhost/api/superadmin/backups/{$runId}/restore-drill")
                ->assertOk();

            $drill->assertJsonPath('data.report.schema.ok', true);
            $drill->assertJsonPath('data.report.relations.ok', true);
            $drill->assertJsonPath('data.report.live_untouched', true);
            $this->assertGreaterThanOrEqual(1, $drill->json('data.report.live_delta.tenants'));
            $this->assertNotNull(Tenant::query()->find('backup-after'));
            $this->assertSame([], glob($directory.DIRECTORY_SEPARATOR.'drills'.DIRECTORY_SEPARATOR.'*.sqlite') ?: []);
            $this->assertDatabaseHas('backup_runs', ['id' => $runId, 'status' => 'completed']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_support_access_is_read_only_scoped_to_one_shop_expires_and_is_audited(): void
    {
        $tenantA = $this->makeTenant('access-a');
        $tenantB = $this->makeTenant('access-b');
        $platformUser = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_support']);
        Sanctum::actingAs($platformUser);

        $started = $this->postJson('http://platform.localhost/api/superadmin/support-access', [
            'tenant_id' => $tenantA->id,
            'reason' => 'Kiểm tra lỗi giao diện shop A',
            'duration_minutes' => 5,
        ])->assertCreated()
            ->assertJsonPath('data.read_only', true)
            ->assertJsonPath('data.tenant_id', $tenantA->id);
        $sessionId = $started->json('data.id');

        $this->withHeader('X-Support-Session', (string) $sessionId)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertOk()
            ->assertJsonPath('data.support_access.session_id', $sessionId)
            ->assertJsonPath('data.support_access.read_only', true)
            ->assertHeader('X-Support-Session', (string) $sessionId);

        $this->withHeader('X-Support-Session', (string) $sessionId)
            ->postJson('http://localhost/api/admin/support-tickets', ['subject' => 'x', 'body' => 'y'])
            ->assertForbidden()->assertJsonPath('code', 'support_read_only');

        $this->withHeader('X-Support-Session', (string) $sessionId)
            ->postJson('http://localhost/api/admin/payments/sepay-bank-hub/link')
            ->assertForbidden()->assertJsonPath('code', 'support_forbidden');

        $this->withHeader('X-Support-Session', (string) $sessionId)
            ->withHeader('X-Tenant-Id', $tenantB->id)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertForbidden()->assertJsonPath('code', 'support_access_expired');

        $audit = AuditLog::query()->where('action', 'support_access.read')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($platformUser->id, (int) $audit->actor_id);
        $this->assertSame($sessionId, $audit->metadata['support_session_id']);

        $this->travel(6)->minutes();
        $this->withHeader('X-Support-Session', (string) $sessionId)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertForbidden()->assertJsonPath('code', 'support_access_expired');

        $second = $this->postJson('http://platform.localhost/api/superadmin/support-access', [
            'tenant_id' => $tenantA->id,
            'reason' => 'Kiểm tra ngắn',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data.id');
        $this->postJson("http://platform.localhost/api/superadmin/support-access/{$second}/end")
            ->assertOk()->assertJsonPath('data.active', false);
        $this->withHeader('X-Support-Session', (string) $second)
            ->getJson('http://localhost/api/admin/access-context')
            ->assertForbidden()->assertJsonPath('code', 'support_access_expired');
    }

    public function test_analytics_and_dashboard_read_central_daily_metrics_with_partial_status_and_gmv_reconciliation(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $tenantA = $this->makeTenant('metric-a', 'active');
        $tenantB = $this->makeTenant('metric-b', 'active');
        $day = now('Asia/Ho_Chi_Minh')->toDateString();

        TenantDailyMetric::create([
            'tenant_id' => $tenantA->id,
            'metric_date' => $day,
            'orders_count' => 2,
            'gmv' => 300000,
            'sandbox_paid_orders' => 1,
            'sandbox_paid_amount' => 100000,
            'source_status' => 'ok',
            'aggregated_at' => now(),
        ]);
        $metricB = TenantDailyMetric::create([
            'tenant_id' => $tenantB->id,
            'metric_date' => $day,
            'orders_count' => 1,
            'gmv' => 200000,
            'sandbox_paid_orders' => 1,
            'sandbox_paid_amount' => 200000,
            'source_status' => 'ok',
            'aggregated_at' => now(),
        ]);

        Sanctum::actingAs($superadmin);
        $response = $this->getJson("http://platform.localhost/api/superadmin/analytics?from={$day}&to={$day}")
            ->assertOk();
        $response->assertJsonPath('data.kpis.commerce.available', true)
            ->assertJsonPath('data.kpis.commerce.partial', false)
            ->assertJsonPath('data.kpis.commerce.source', 'tenant_daily_metrics')
            ->assertJsonPath('data.kpis.commerce.orders', 3)
            ->assertJsonPath('data.kpis.commerce.gmv', 500000)
            ->assertJsonPath('data.kpis.commerce.sandbox_paid_orders', 2)
            ->assertJsonPath('data.kpis.commerce.sandbox_paid_amount', 300000)
            ->assertJsonPath('data.kpis.commerce.non_sandbox_gmv', 200000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.gmv', 500000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.sandbox_paid_amount', 300000)
            ->assertJsonPath('data.kpis.commerce.reconciliation.non_sandbox_gmv', 200000)
            ->assertJsonPath('data.kpis.commerce.expected_tenant_days', 2)
            ->assertJsonPath('data.kpis.commerce.recorded_tenant_days', 2);
        $this->assertNotContains('commerce (scheduled tenant daily metrics)', $response->json('data.partial_sources'));

        $this->getJson("http://platform.localhost/api/superadmin/dashboard?extended=1&from={$day}&to={$day}")
            ->assertOk()
            ->assertJsonPath('data.commerce.gmv', 500000)
            ->assertJsonPath('data.commerce.available', true)
            ->assertJsonPath('data.commerce.partial', false);

        $metricB->forceFill(['source_status' => 'error', 'error' => 'orders table missing'])->save();
        $partial = $this->getJson("http://platform.localhost/api/superadmin/analytics?from={$day}&to={$day}")
            ->assertOk()
            ->assertJsonPath('data.kpis.commerce.available', true)
            ->assertJsonPath('data.kpis.commerce.partial', true)
            ->assertJsonPath('data.kpis.commerce.tenants_unavailable', 1)
            ->assertJsonPath('data.kpis.commerce.missing_tenant_days', 1);
        $this->assertContains('commerce (scheduled tenant daily metrics)', $partial->json('data.partial_sources'));

        TenantDailyMetric::query()->where('tenant_id', $tenantB->id)->delete();
        $this->getJson("http://platform.localhost/api/superadmin/analytics?from={$day}&to={$day}")
            ->assertOk()
            ->assertJsonPath('data.kpis.commerce.partial', true)
            ->assertJsonPath('data.kpis.commerce.recorded_tenant_days', 1);
    }

    public function test_postgres_restore_drill_creates_new_isolated_database_and_cleans_up(): void
    {
        $directory = storage_path('app/private/test-pg-drill-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        $filename = 'central-test.dump';
        File::put($directory.DIRECTORY_SEPARATOR.$filename, 'PGDMP-DUMMY');
        config([
            'platform.backup.directory' => $directory,
            'platform.backup.pg_drill' => [
                'enabled' => true,
                'isolated' => true,
                'host' => 'isolated-pg.test',
                'port' => 5432,
                'username' => 'drill',
                'password' => 'drill-secret',
                'maintenance_database' => 'postgres',
            ],
        ]);

        $actor = User::factory()->create(['is_super_admin' => true]);
        $run = BackupRun::create([
            'filename' => $filename,
            'disk' => 'local',
            'scope' => 'central',
            'status' => 'completed',
            'started_at' => now(),
            'finished_at' => now(),
            'size_bytes' => strlen('PGDMP-DUMMY'),
            'checksum' => hash('sha256', 'PGDMP-DUMMY'),
            'triggered_by' => $actor->id,
        ]);

        $commands = [];
        Process::fake(function ($process) use (&$commands) {
            $cmd = is_array($process->command) ? $process->command : [$process->command];
            $commands[] = $cmd;
            $bin = basename((string) $cmd[0]);
            $flat = implode(' ', $cmd);

            if ($bin === 'createdb' || $bin === 'pg_restore' || $bin === 'dropdb') {
                return Process::result();
            }

            if ($bin === 'psql') {
                if (str_contains($flat, 'information_schema.tables')) {
                    return Process::result(output: implode("\n", [
                        'audit_logs', 'domains', 'platform_invoices', 'plans',
                        'subscriptions', 'tenants', 'user_tenants', 'users',
                    ]));
                }
                if (preg_match('/SELECT COUNT\(\*\) FROM "([^"]+)"/', $flat, $matches)) {
                    $counts = [
                        'tenants' => 3, 'users' => 2, 'plans' => 1, 'subscriptions' => 2,
                        'platform_invoices' => 1, 'domains' => 2, 'user_tenants' => 3, 'audit_logs' => 4,
                    ];

                    return Process::result(output: (string) ($counts[$matches[1]] ?? 0));
                }
                if (str_contains($flat, 'FROM subscriptions s') && str_contains($flat, 'FROM domains d')) {
                    return Process::result(output: '0|0|0|0|0');
                }
            }

            return Process::result();
        });

        try {
            $report = app(BackupService::class)->restorePostgresDrill($run, $actor);

            $this->assertTrue($report['schema']['ok']);
            $this->assertSame([], $report['schema']['missing']);
            $this->assertSame(3, $report['tables']['tenants']);
            $this->assertSame(2, $report['tables']['subscriptions']);
            $this->assertTrue($report['relations']['ok']);
            $this->assertTrue($report['cleanup']['dropped']);
            $this->assertNull($report['live_delta']);
            $this->assertTrue($report['live_untouched']);
            $this->assertStringStartsWith('tenantify_drill_', $report['isolated_target']);
            $this->assertStringNotContainsString('drill-secret', json_encode($report));

            $createdDb = null;
            $restoreDb = null;
            $droppedDb = null;
            $psqlDbs = [];

            foreach ($commands as $cmd) {
                $bin = basename((string) $cmd[0]);
                if ($bin === 'createdb') {
                    $createdDb = $cmd[count($cmd) - 1];
                } elseif ($bin === 'pg_restore') {
                    foreach ($cmd as $arg) {
                        if (str_starts_with($arg, '--dbname=')) {
                            $restoreDb = substr($arg, 9);
                        }
                    }
                } elseif ($bin === 'dropdb') {
                    $droppedDb = $cmd[count($cmd) - 1];
                } elseif ($bin === 'psql') {
                    foreach ($cmd as $arg) {
                        if (str_starts_with($arg, '--dbname=')) {
                            $psqlDbs[] = substr($arg, 9);
                        }
                    }
                }
            }

            $this->assertSame($report['isolated_target'], $createdDb);
            $this->assertSame($report['isolated_target'], $restoreDb);
            $this->assertSame($report['isolated_target'], $droppedDb);
            $this->assertSame([$report['isolated_target']], array_values(array_unique($psqlDbs)));
            $this->assertNotNull($run->fresh()->restore_drill_at);
            $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restore_drilled', 'status' => 'success']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_postgres_restore_drill_fails_closed_when_unconfigured_or_createdb_fails(): void
    {
        $directory = storage_path('app/private/test-pg-drill-fail-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        $filename = 'central-test.dump';
        File::put($directory.DIRECTORY_SEPARATOR.$filename, 'PGDMP-DUMMY');
        $actor = User::factory()->create(['is_super_admin' => true]);
        $run = BackupRun::create([
            'filename' => $filename,
            'disk' => 'local',
            'scope' => 'central',
            'status' => 'completed',
            'checksum' => hash('sha256', 'PGDMP-DUMMY'),
        ]);
        config(['platform.backup.directory' => $directory]);

        try {
            Process::fake();

            foreach ([
                ['enabled' => false, 'isolated' => true, 'host' => 'isolated-pg.test', 'username' => 'drill', 'password' => '', 'maintenance_database' => 'postgres'],
                ['enabled' => true, 'isolated' => false, 'host' => 'isolated-pg.test', 'username' => 'drill', 'password' => '', 'maintenance_database' => 'postgres'],
                ['enabled' => true, 'isolated' => true, 'host' => '', 'username' => 'drill', 'password' => '', 'maintenance_database' => 'postgres'],
            ] as $config) {
                config(['platform.backup.pg_drill' => $config]);
                $caught = false;
                try {
                    app(BackupService::class)->restorePostgresDrill($run, $actor);
                } catch (RuntimeException) {
                    $caught = true;
                }
                $this->assertTrue($caught, 'Restore drill must fail closed for incomplete/un-isolated config.');
            }

            Process::assertNothingRan();

            config(['platform.backup.pg_drill' => [
                'enabled' => true,
                'isolated' => true,
                'host' => 'isolated-pg.test',
                'port' => 5432,
                'username' => 'drill',
                'password' => '',
                'maintenance_database' => 'postgres',
            ]]);
            $bins = [];
            Process::fake(function ($process) use (&$bins) {
                $cmd = is_array($process->command) ? $process->command : [$process->command];
                $bin = basename((string) $cmd[0]);
                $bins[] = $bin;

                if ($bin === 'createdb') {
                    return Process::result(exitCode: 1, errorOutput: 'database already exists');
                }

                return Process::result();
            });

            $caught = false;
            try {
                app(BackupService::class)->restorePostgresDrill($run, $actor);
            } catch (RuntimeException) {
                $caught = true;
            }

            $this->assertTrue($caught);
            $this->assertSame(['createdb'], $bins);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
