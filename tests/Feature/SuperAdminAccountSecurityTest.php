<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\PlatformLoginAttempt;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminAccountSecurityTest extends TestCase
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

    public function test_lock_invalidates_existing_tokens_blocks_login_and_unlock_requires_new_login(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $target = User::factory()->create(['email' => 'locked@example.test', 'password' => 'Secret123!']);
        $adminToken = $admin->createToken('admin')->plainTextToken;
        $oldToken = $target->createToken('browser')->plainTextToken;
        $otherToken = $target->createToken('mobile')->plainTextToken;

        $this->withToken($adminToken)
            ->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/lock", ['reason' => 'Nghi ngờ gian lận'])
            ->assertOk()
            ->assertJsonPath('data.is_locked', true)
            ->assertJsonPath('data.locked_reason', 'Nghi ngờ gian lận');

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $target->id)->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('http://localhost/api/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson('http://localhost/api/auth/me')->assertUnauthorized();

        $this->postJson('http://localhost/api/auth/login', [
            'email' => 'locked@example.test',
            'password' => 'Secret123!',
        ])->assertStatus(403)->assertJsonPath('code', 'account_locked');

        $this->withToken($adminToken)
            ->postJson("http://platform.localhost/api/superadmin/users/{$target->id}/unlock")
            ->assertOk()
            ->assertJsonPath('data.is_locked', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('http://localhost/api/auth/me')->assertUnauthorized();

        $this->postJson('http://localhost/api/auth/login', [
            'email' => 'locked@example.test',
            'password' => 'Secret123!',
        ])->assertOk()->assertJsonStructure(['data', 'meta' => ['token']]);

        $loginToken = $this->postJson('http://localhost/api/auth/login', [
            'email' => 'locked@example.test',
            'password' => 'Secret123!',
        ])->json('meta.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($loginToken)->getJson('http://localhost/api/auth/me')->assertOk()->assertJsonPath('data.email', 'locked@example.test');

        $this->assertDatabaseHas('audit_logs', ['action' => 'user.locked', 'status' => 'success']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.unlocked', 'status' => 'success']);
    }

    public function test_user_resource_exposes_platform_fields_and_removed_panel_is_absent(): void
    {
        $restricted = User::factory()->create([
            'email' => 'viewer@example.test',
            'password' => 'Secret123!',
            'is_super_admin' => false,
            'platform_role' => 'platform_viewer',
        ]);
        $regular = User::factory()->create([
            'email' => 'regular@example.test',
            'password' => 'Secret123!',
            'is_super_admin' => false,
        ]);
        $legacySuper = User::factory()->create([
            'email' => 'legacy@example.test',
            'password' => 'Secret123!',
            'is_super_admin' => true,
        ]);

        $login = $this->postJson('http://localhost/api/auth/login', [
            'email' => 'viewer@example.test',
            'password' => 'Secret123!',
        ])->assertOk()
            ->assertJsonPath('data.is_super_admin', false)
            ->assertJsonPath('data.is_platform_user', true)
            ->assertJsonPath('data.platform_role', 'platform_viewer');

        $this->app['auth']->forgetGuards();
        $this->withToken($login->json('meta.token'))
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.is_super_admin', false)
            ->assertJsonPath('data.is_platform_user', true)
            ->assertJsonPath('data.platform_role', 'platform_viewer');

        $this->postJson('http://localhost/api/auth/login', [
            'email' => 'regular@example.test',
            'password' => 'Secret123!',
        ])->assertOk()
            ->assertJsonPath('data.is_super_admin', false)
            ->assertJsonPath('data.is_platform_user', false)
            ->assertJsonPath('data.platform_role', null);

        $this->postJson('http://localhost/api/auth/login', [
            'email' => 'legacy@example.test',
            'password' => 'Secret123!',
        ])->assertOk()
            ->assertJsonPath('data.is_super_admin', true)
            ->assertJsonPath('data.is_platform_user', true)
            ->assertJsonPath('data.platform_role', 'super_admin');

        $this->assertFalse(class_exists('Filament\\Panel'));
        $this->assertFalse(Route::has('filament.superadmin.auth.login'));

        $this->get('http://platform.localhost/superadmin')->assertNotFound();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($legacySuper);
        $this->getJson('http://platform.localhost/api/superadmin/dashboard')->assertOk();
        $this->getJson('http://platform.localhost/api/superadmin/access-context')
            ->assertOk()
            ->assertJsonPath('data.role', 'super_admin');

        $lockedSuper = User::factory()->create([
            'is_super_admin' => true,
            'platform_role' => 'super_admin',
            'locked_at' => now(),
        ]);
        Sanctum::actingAs($lockedSuper);
        $this->getJson('http://platform.localhost/api/superadmin/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_locked');

        $activeSuper = User::factory()->create(['is_super_admin' => true]);
        $otherSuper = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($activeSuper);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$otherSuper->id}/lock", ['reason' => 'Khóa thử'])
            ->assertOk();
        $this->assertNotNull($otherSuper->fresh()->locked_at);

        Sanctum::actingAs($restricted);
        $this->getJson('http://platform.localhost/api/superadmin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_tenants', 0);
    }

    public function test_last_active_superadmin_cannot_be_locked_or_demoted_and_access_can_be_removed_completely(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        $platformAdmin = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_admin']);

        Sanctum::actingAs($platformAdmin);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/lock", ['reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('user');
        $this->assertNull($superadmin->fresh()->locked_at);

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/lock", ['reason' => 'x'])
            ->assertStatus(422);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/platform-role", [
            'platform_role' => 'platform_viewer',
        ])->assertStatus(422)->assertJsonValidationErrors('platform_role');
        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/super-admin", [
            'is_super_admin' => false,
        ])->assertStatus(422);
        $this->assertSame('super_admin', $superadmin->fresh()->platform_role);
        $this->assertTrue((bool) $superadmin->fresh()->is_super_admin);

        $guardBlocked = false;
        try {
            $superadmin->fresh()->forceFill(['platform_role' => 'platform_viewer', 'is_super_admin' => false])->save();
        } catch (ValidationException) {
            $guardBlocked = true;
        }
        $this->assertTrue($guardBlocked);
        $this->assertSame('super_admin', $superadmin->fresh()->platform_role);

        Sanctum::actingAs($platformAdmin);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$superadmin->id}/platform-role", [
            'platform_role' => 'platform_viewer',
        ])->assertForbidden();

        $second = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/users/{$second->id}/platform-role", [
            'platform_role' => 'platform_viewer',
            'reason' => 'Hạ xuống chỉ xem',
        ])->assertOk()
            ->assertJsonPath('data.platform_role', 'platform_viewer')
            ->assertJsonPath('data.is_super_admin', false);

        $this->putJson("http://platform.localhost/api/superadmin/users/{$second->id}/super-admin", [
            'is_super_admin' => false,
        ])->assertOk()
            ->assertJsonPath('data.platform_role', null)
            ->assertJsonPath('data.is_platform_user', false)
            ->assertJsonPath('data.is_super_admin', false);
        $this->assertNull($second->fresh()->platform_role);
        $this->assertFalse((bool) $second->fresh()->is_super_admin);
    }

    public function test_role_changes_and_platform_access_removal_respected_by_existing_session_token(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        $superadminToken = $superadmin->createToken('super')->plainTextToken;
        $target = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_admin']);
        $targetToken = $target->createToken('target')->plainTextToken;
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'role-session-shop', 'status' => 'active']));

        $this->app['auth']->forgetGuards();
        $this->withToken($targetToken)->getJson('http://platform.localhost/api/superadmin/dashboard')->assertOk();
        $this->withToken($targetToken)->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'active',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($superadminToken)->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/platform-role", [
            'platform_role' => 'platform_viewer',
            'reason' => 'Giảm quyền',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($targetToken)->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
        ])->assertForbidden();
        $this->withToken($targetToken)->getJson('http://platform.localhost/api/superadmin/dashboard')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($superadminToken)->putJson("http://platform.localhost/api/superadmin/users/{$target->id}/platform-role", [
            'platform_role' => null,
            'reason' => 'Gỡ quyền nền tảng',
        ])->assertOk()
            ->assertJsonPath('data.platform_role', null)
            ->assertJsonPath('data.is_platform_user', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($targetToken)->getJson('http://platform.localhost/api/superadmin/dashboard')->assertForbidden();
        $this->assertSame('active', $tenant->fresh()->status);
    }

    public function test_revoke_single_session_keeps_other_sessions_and_records_login_attempts(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $adminToken = $admin->createToken('admin')->plainTextToken;
        $user = User::factory()->create(['email' => 'multi@example.test', 'password' => 'Secret123!']);
        $tokenOne = $user->createToken('one')->plainTextToken;
        $tokenTwo = $user->createToken('two')->plainTextToken;

        $this->postJson('http://localhost/api/auth/login', [
            'email' => 'multi@example.test',
            'password' => 'wrong-password',
        ])->assertStatus(422);

        $this->withToken($adminToken)
            ->postJson("http://platform.localhost/api/superadmin/users/{$user->id}/verify-email")
            ->assertOk();

        $sessions = $this->withToken($adminToken)
            ->getJson("http://platform.localhost/api/superadmin/users/{$user->id}/sessions")
            ->assertOk()
            ->assertJsonPath('meta.count', 2);

        $tokenId = $sessions->json('data.0.id');

        $this->withToken($adminToken)
            ->deleteJson("http://platform.localhost/api/superadmin/users/{$user->id}/sessions/{$tokenId}")
            ->assertOk();

        $survivor = $tokenOne === $tokenTwo ? null : ((PersonalAccessToken::query()->where('tokenable_id', $user->id)->first()?->id) === $tokenId ? $tokenTwo : $tokenOne);

        $this->assertNotNull($survivor);
        $this->app['auth']->forgetGuards();
        $this->withToken($survivor)->getJson('http://localhost/api/auth/me')->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson('http://platform.localhost/api/superadmin/security/login-attempts?email=multi@example.test')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.outcome', 'failed');

        $this->assertSame(1, PlatformLoginAttempt::query()->where('email', 'multi@example.test')->where('outcome', 'failed')->count());
    }

    public function test_login_attempt_date_filters_use_vietnam_local_day_bounds_and_keep_explicit_datetimes(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'is_super_admin' => true,
            'platform_role' => 'super_admin',
        ]));

        $email = 'date-filter@example.test';
        $timestamps = [
            'before' => '2026-12-21 16:59:59',
            'start' => '2026-12-21 17:00:00',
            'inside' => '2026-12-22 16:59:59',
            'next' => '2026-12-22 17:00:00',
        ];

        foreach ($timestamps as $label => $utc) {
            PlatformLoginAttempt::create([
                'email' => $email,
                'ip' => '203.0.113.10',
                'outcome' => 'failed',
                'failure_reason' => $label,
                'created_at' => Carbon::parse($utc, 'UTC'),
            ]);
        }

        $url = 'http://platform.localhost/api/superadmin/security/login-attempts?email='.urlencode($email);

        $day = $this->getJson($url.'&from=2026-12-22&to=2026-12-22')->assertOk();
        $day->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['start', 'inside'], array_column($day->json('data'), 'failure_reason'));

        $fromOnly = $this->getJson($url.'&from=2026-12-22')->assertOk();
        $fromOnly->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['start', 'inside', 'next'], array_column($fromOnly->json('data'), 'failure_reason'));

        $toOnly = $this->getJson($url.'&to=2026-12-22')->assertOk();
        $toOnly->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['before', 'start', 'inside'], array_column($toOnly->json('data'), 'failure_reason'));

        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 4);

        $explicitFrom = $this->getJson($url.'&from='.urlencode('2026-12-22 00:00:00'))->assertOk();
        $explicitFrom->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['inside', 'next'], array_column($explicitFrom->json('data'), 'failure_reason'));

        $explicitTo = $this->getJson($url.'&to='.urlencode('2026-12-21 17:00:00'))->assertOk();
        $explicitTo->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['before', 'start'], array_column($explicitTo->json('data'), 'failure_reason'));

        $offsetInstant = urlencode('2026-12-22T00:00:00+07:00');
        $offsetFrom = $this->getJson($url.'&from='.$offsetInstant)->assertOk();
        $offsetFrom->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(['start', 'inside', 'next'], array_column($offsetFrom->json('data'), 'failure_reason'));

        $offsetTo = $this->getJson($url.'&to='.$offsetInstant)->assertOk();
        $offsetTo->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['before', 'start'], array_column($offsetTo->json('data'), 'failure_reason'));
    }
}
