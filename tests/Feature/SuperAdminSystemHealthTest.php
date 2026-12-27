<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SystemAlert;
use App\Models\SystemHealthSnapshot;
use App\Models\User;
use App\Services\Platform\ApiHealthSamples;
use App\Services\Platform\SystemProbe;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminSystemHealthTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://platform.localhost/api/superadmin/system-health';

    public function test_read_endpoints_never_measure_write_or_pollute_api_samples_and_no_manual_route_exists(): void
    {
        $this->travelTo(now()->parse('2026-12-27 04:30:03 UTC'));
        Sanctum::actingAs(User::factory()->create(['platform_role' => 'platform_viewer']));
        $this->app->bind(SystemProbe::class, fn () => throw new \LogicException('Read endpoints must never resolve a probe'));
        $auditCount = AuditLog::count();

        foreach (range(1, 3) as $tab) {
            $this->getJson(self::URL)->assertOk()->assertExactJson(['data' => null]);
            $this->getJson(self::URL.'/snapshots')->assertOk()
                ->assertJsonPath('data.latest', null)->assertJsonCount(0, 'data.history')
                ->assertJsonPath('data.window_minutes', 30)->assertJsonPath('data.collected_every_seconds', 60);
        }

        $this->postJson(self::URL.'/check')->assertNotFound();
        $this->assertSame(0, SystemHealthSnapshot::count());
        $this->assertSame(0, SystemAlert::count());
        $this->assertSame($auditCount, AuditLog::count());
        $this->travel(1)->minute();
        $this->assertSame(0, app(ApiHealthSamples::class)->previousMinute()['count']);
    }

    public function test_cross_role_or_unauthenticated_requests_cannot_read_health(): void
    {
        foreach ([self::URL, self::URL.'/snapshots'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        Sanctum::actingAs(User::factory()->create(['platform_role' => 'platform_finance']));
        foreach ([self::URL, self::URL.'/snapshots'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->assertSame(0, SystemHealthSnapshot::count());
    }

    public function test_only_latest_row_per_minute_within_window_is_returned_without_fabricating_p95(): void
    {
        $this->travelTo(now()->parse('2026-12-27 04:30:20 UTC'));
        Sanctum::actingAs(User::factory()->create(['platform_role' => 'platform_viewer']));
        $this->stored(now()->subHours(2), ['cpu' => ['value' => 99]]);
        $this->getJson(self::URL.'/snapshots')->assertOk()->assertJsonCount(0, 'data.history')->assertJsonPath('data.latest.metrics.cpu.value', 99);

        $this->stored(now()->subMinutes(29)->startOfMinute(), ['cpu' => ['value' => 10]]);
        $this->stored(now()->subMinute()->startOfMinute(), ['cpu' => ['value' => 12]]);
        $this->stored(now()->subMinute(), ['cpu' => ['value' => 0], 'api' => ['sample_count' => 3, 'latency_ms' => 21]]);
        $this->stored(now(), ['memory' => ['value' => 19.5], 'api' => ['sample_count' => 0, 'latency_p95_ms' => 0]]);
        $this->stored(now()->addMinute(), ['cpu' => ['value' => 100]]);

        $this->getJson(self::URL.'/snapshots')->assertOk()->assertJsonCount(3, 'data.history')
            ->assertJsonPath('data.history.0.cpu_percent', 10)
            ->assertJsonPath('data.history.1.cpu_percent', 0)
            ->assertJsonPath('data.history.1.api_sample_count', null)
            ->assertJsonPath('data.history.1.api_p95_ms', null)
            ->assertJsonPath('data.history.2.api_sample_count', 0)
            ->assertJsonPath('data.history.2.api_p95_ms', null)
            ->assertJsonPath('data.history.2.cpu_percent', null)
            ->assertJsonPath('data.latest.metrics.memory.value', 19.5);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.metrics.memory.value', 19.5);
    }

    public function test_scheduler_collects_once_per_minute_independently_of_readers_and_can_prune_only_its_own_history(): void
    {
        $this->travelTo(now()->parse('2026-12-27 04:30:01 UTC'));
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'system-health:collect'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        $lock = Cache::lock('platform:system-health:collect', 180);
        $this->assertTrue($lock->get());
        $this->artisan('system-health:collect')->assertSuccessful();
        $this->assertSame(0, SystemHealthSnapshot::count());
        $lock->release();

        $probe = $this->mock(SystemProbe::class);
        $probe->shouldReceive('cpuPercent')->twice()->andReturn(95.0, 10.0);
        $probe->shouldReceive('memoryPercent')->twice()->andReturn(null);
        $probe->shouldReceive('diskUsage')->twice()->andReturn(['percent' => null, 'free_bytes' => null, 'total_bytes' => null]);
        $probe->shouldReceive('database')->twice()->andReturn(['ok' => true, 'latency_ms' => 1.0, 'error' => null]);
        $probe->shouldReceive('queue')->twice()->andReturn(['pending' => 0, 'failed' => 0]);
        $probe->shouldReceive('uptimeSeconds')->twice()->andReturn(null);

        foreach (range(1, 20) as $milliseconds) {
            app(ApiHealthSamples::class)->record($milliseconds, false);
        }
        $this->travel(1)->minute();
        $this->artisan('system-health:collect')->assertSuccessful();
        $this->artisan('system-health:collect')->assertSuccessful();
        $this->assertSame(1, SystemHealthSnapshot::count());
        $this->assertDatabaseHas('system_alerts', ['key' => 'cpu_high', 'status' => 'open', 'message' => 'Tải hệ thống vượt ngưỡng']);
        Sanctum::actingAs(User::factory()->create(['platform_role' => 'platform_viewer']));
        $this->getJson(self::URL.'/snapshots')->assertOk()
            ->assertJsonPath('data.latest.metrics.api.latency_ms', 10.5)
            ->assertJsonPath('data.history.0.api_p95_ms', 19)
            ->assertJsonPath('data.history.0.api_sample_count', 20)
            ->assertJsonPath('data.history.0.memory_percent', null);

        $this->travel(1)->minute();
        $this->artisan('system-health:collect')->assertSuccessful();
        $this->assertSame(2, SystemHealthSnapshot::count());
        $this->assertDatabaseHas('system_alerts', ['key' => 'cpu_high', 'status' => 'resolved']);
        $this->getJson(self::URL.'/snapshots')->assertJsonPath('data.history.1.api_p95_ms', null)
            ->assertJsonPath('data.latest.metrics.api.sample_count', 0);

        $legacy = $this->stored(now()->subDays(10), []);
        $obsolete = $this->stored(now()->subDays(10), [], 'scheduler');
        $this->artisan('model:prune', ['--model' => [SystemHealthSnapshot::class]])->assertSuccessful();
        $this->assertModelExists($legacy);
        $this->assertModelMissing($obsolete);
        $this->assertSame(3, SystemHealthSnapshot::count());
    }

    public function test_latency_sample_is_bounded_per_completed_minute_and_discards_invalid_or_expired_data(): void
    {
        $this->travelTo(now()->parse('2026-12-27 04:30:01 UTC'));
        $samples = app(ApiHealthSamples::class);
        $samples->record(-1, false);
        $samples->record(INF, false);
        for ($i = 1; $i <= 260; $i++) {
            $samples->record($i, $i % 2 === 0);
        }
        $this->assertSame(0, $samples->previousMinute()['count']);
        $this->travel(1)->minute();
        $samples->record(1000, true);
        $result = $samples->previousMinute();
        $this->assertSame(256, $result['count']);
        $this->assertSame(244.0, $result['latency_p95_ms']);
        $this->assertSame(128, $result['errors']);
        $this->travel(1)->minute();
        $this->assertSame(1, $samples->previousMinute()['count']);
        $this->assertSame(1000.0, $samples->previousMinute()['latency_p95_ms']);
        $this->travel(5)->minutes();
        $this->assertNull($samples->previousMinute()['latency_p95_ms']);
        $this->travel(1)->minute(); // Reuse the first physical minute slot after a full rotation.
        $samples->record(7.5, false);
        $this->travel(1)->minute();
        $this->assertSame(1, $samples->previousMinute()['count']);
        $this->assertSame(7.5, $samples->previousMinute()['latency_p95_ms']);
    }

    private function stored(Carbon $at, array $metrics, ?string $source = null): SystemHealthSnapshot
    {
        return SystemHealthSnapshot::create([
            'metrics' => ['metrics' => $metrics, 'collected_at' => $at->toIso8601String()] + ($source ? ['source' => $source] : []),
            'status' => 'ok',
            'created_at' => $at,
        ]);
    }
}
