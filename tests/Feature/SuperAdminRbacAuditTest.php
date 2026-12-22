<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Platform\AuditLogger;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class SuperAdminRbacAuditTest extends TestCase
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

    public function test_read_only_role_cannot_mutate_and_denied_attempts_are_audited(): void
    {
        $viewer = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_viewer']);
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        Sanctum::actingAs($viewer);

        $this->getJson('http://platform.localhost/api/superadmin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_tenants', 1);

        $this->getJson('http://platform.localhost/api/superadmin/access-context')
            ->assertOk()
            ->assertJsonPath('data.role', 'platform_viewer')
            ->assertJsonPath('data.is_super_admin', false);

        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", ['status' => 'suspended'])
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'tenants.manage');

        $denied = AuditLog::query()->where('status', 'denied')->latest('id')->first();
        $this->assertNotNull($denied);
        $this->assertSame($viewer->id, (int) $denied->actor_id);
        $this->assertSame('permission.denied', $denied->action);
        $this->assertSame('tenants.manage', $denied->metadata['permission']);
        $this->assertSame('active', $tenant->fresh()->status);

        $this->getJson('http://platform.localhost/api/superadmin/audit-logs?status=denied&action=permission.denied')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', 'denied');
    }

    public function test_audit_logs_are_append_only_and_redact_sensitive_changes(): void
    {
        $log = app(AuditLogger::class)->record(
            User::factory()->create(['platform_role' => 'super_admin']),
            'test.sensitive',
            'user',
            1,
            'success',
            'test',
            ['password' => 'plain', 'nested' => ['api_key' => 'abc', 'note' => 'ok']],
        );

        $this->assertSame('********', $log->changes['password']);
        $this->assertSame('********', $log->changes['nested']['api_key']);
        $this->assertSame('ok', $log->changes['nested']['note']);

        $this->expectException(LogicException::class);
        $log->update(['reason' => 'tampered']);
    }

    public function test_platform_admin_cannot_escalate_to_super_admin_or_change_own_role(): void
    {
        $admin = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_admin']);
        $target = User::factory()->create(['is_super_admin' => false]);
        Sanctum::actingAs($admin);

        $this->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/platform-role", [
            'platform_role' => 'super_admin',
        ])->assertForbidden();

        $this->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/platform-role", [
            'platform_role' => 'platform_viewer',
            'reason' => 'Chỉ xem báo cáo',
        ])->assertForbidden();
        $this->assertNull($target->fresh()->platform_role);

        $superadmin = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        Sanctum::actingAs($superadmin);

        $this->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/platform-role", [
            'platform_role' => 'platform_viewer',
            'reason' => 'Chỉ xem báo cáo',
        ])->assertOk()->assertJsonPath('data.platform_role', 'platform_viewer');

        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/platform-role", [
            'platform_role' => 'platform_viewer',
        ])->assertStatus(422)->assertJsonValidationErrors('platform_role');

        $this->assertSame('platform_admin', $admin->fresh()->platform_role);
        $this->assertSame('platform_viewer', $target->fresh()->platform_role);
        $this->assertSame('super_admin', $superadmin->fresh()->platform_role);
    }

    public function test_audit_log_date_filters_use_vietnam_local_day_bounds_and_keep_explicit_datetimes(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'is_super_admin' => false,
            'platform_role' => 'platform_viewer',
        ]));

        $timestamps = [
            'before' => '2026-12-21 16:59:59',
            'start' => '2026-12-21 17:00:00',
            'inside' => '2026-12-22 16:59:59',
            'next' => '2026-12-22 17:00:00',
        ];

        foreach ($timestamps as $label => $utc) {
            $log = new AuditLog;
            $log->forceFill([
                'action' => 'test.date_filter',
                'status' => 'success',
                'target_type' => $label,
                'created_at' => Carbon::parse($utc, 'UTC'),
                'updated_at' => Carbon::parse($utc, 'UTC'),
            ])->save();
        }

        $url = 'http://platform.localhost/api/superadmin/audit-logs?action=test.date_filter';

        $day = $this->getJson($url.'&from=2026-12-22&to=2026-12-22')->assertOk();
        $day->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['start', 'inside'], array_column($day->json('data'), 'target_type'));

        $fromOnly = $this->getJson($url.'&from=2026-12-22')->assertOk();
        $fromOnly->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['start', 'inside', 'next'], array_column($fromOnly->json('data'), 'target_type'));

        $toOnly = $this->getJson($url.'&to=2026-12-22')->assertOk();
        $toOnly->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['before', 'start', 'inside'], array_column($toOnly->json('data'), 'target_type'));

        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 4);

        $explicitFrom = $this->getJson($url.'&from='.urlencode('2026-12-22 00:00:00'))->assertOk();
        $explicitFrom->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['inside', 'next'], array_column($explicitFrom->json('data'), 'target_type'));

        $explicitTo = $this->getJson($url.'&to='.urlencode('2026-12-21 17:00:00'))->assertOk();
        $explicitTo->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['before', 'start'], array_column($explicitTo->json('data'), 'target_type'));

        $offsetInstant = urlencode('2026-12-22T00:00:00+07:00');
        $offsetFrom = $this->getJson($url.'&from='.$offsetInstant)->assertOk();
        $offsetFrom->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['start', 'inside', 'next'], array_column($offsetFrom->json('data'), 'target_type'));

        $offsetTo = $this->getJson($url.'&to='.$offsetInstant)->assertOk();
        $offsetTo->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['before', 'start'], array_column($offsetTo->json('data'), 'target_type'));
    }
}
