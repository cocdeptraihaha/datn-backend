<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PlatformSettingHistory;
use App\Models\User;
use App\Services\Platform\PlatformSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformMaintenanceConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://platform.localhost/api/superadmin/settings';

    private const PASS = 'maintenance test fixture';

    private const ACTIVE = ['enabled' => true, 'scopes' => ['merchant_admin'], 'message' => 'Bảo trì quản lý'];

    private function login(string $role = 'super_admin'): void
    {
        Sanctum::actingAs(User::factory()->create([
            'platform_role' => $role,
            'password' => Hash::make(self::PASS),
        ]));
    }

    private function body(array $value, ?string $password = self::PASS): array
    {
        $body = ['settings' => ['platform.maintenance' => $value]];

        if ($password !== null) {
            $body['current_password'] = $password;
        }

        return $body;
    }

    private function publicStatus(string $scope, bool $enabled): void
    {
        $this->getJson('http://localhost/api/maintenance-status/'.$scope)
            ->assertOk()->assertJsonPath('enabled', $enabled);
    }

    public function test_only_an_authorized_admin_can_enable_and_must_confirm_their_own_password(): void
    {
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertUnauthorized();
        $this->login('platform_viewer');
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertForbidden();
        $this->login();
        $this->putJson(self::URL, $this->body(self::ACTIVE, null))->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson(self::URL, $this->body(self::ACTIVE, 'incorrect'))->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame(0, PlatformSettingHistory::query()->count());
        $this->publicStatus('merchant_admin', false);
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertOk();
        $this->publicStatus('merchant_admin', true);
        $this->publicStatus('storefront', false);
    }

    public function test_disable_uses_persisted_scope_and_message_and_reopens_every_surface(): void
    {
        $this->login();
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertOk();
        $draft = ['enabled' => false, 'scopes' => ['storefront'], 'message' => 'Unapplied draft'];
        $this->putJson(self::URL, $this->body($draft, 'incorrect'))->assertUnprocessable();
        $this->publicStatus('merchant_admin', true);
        $this->putJson(self::URL, $this->body($draft))->assertOk();
        $this->assertSame(array_replace(self::ACTIVE, ['enabled' => false]), app(PlatformSettingsService::class)->maintenance());
        $this->publicStatus('merchant_admin', false);
        $this->publicStatus('storefront', false);
        $this->putJson(self::URL, $this->body(['enabled' => false]))->assertOk();
        $this->assertSame(2, PlatformSettingHistory::query()->count());

        $stored = json_encode([AuditLog::query()->get(), PlatformSettingHistory::query()->get()], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::PASS, $stored);
        $this->assertStringNotContainsString('current_password', $stored);
        $this->assertStringNotContainsString('Unapplied draft', $stored);
    }

    public function test_enabled_state_requires_nonempty_recognized_scopes_and_rejects_credential_fields_in_settings(): void
    {
        $this->login();
        foreach ([
            ['enabled' => true, 'scopes' => []],
            ['enabled' => true, 'scopes' => ['superadmin']],
            ['enabled' => true, 'scopes' => [['storefront']]],
            ['enabled' => true, 'scopes' => ['storefront'], 'current_password' => self::PASS],
            ['scopes' => ['storefront']],
        ] as $invalid) {
            $this->putJson(self::URL, $this->body($invalid))->assertUnprocessable();
        }
        $this->publicStatus('storefront', false);
        $this->assertSame(0, PlatformSettingHistory::query()->count());
    }

    public function test_active_scope_changes_and_restores_also_require_password_but_email_restores_do_not(): void
    {
        $this->login('platform_admin');
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertOk();
        $newScope = array_replace(self::ACTIVE, ['scopes' => ['storefront']]);
        $this->putJson(self::URL, $this->body($newScope, null))->assertUnprocessable();
        $this->publicStatus('storefront', false);
        $this->putJson(self::URL, $this->body(['enabled' => false]))->assertOk();
        $restore = self::URL.'/history/'.PlatformSettingHistory::query()->latest('id')->firstOrFail()->id.'/restore';
        $this->postJson($restore)->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson($restore, ['current_password' => 'incorrect'])->assertUnprocessable();
        $this->publicStatus('merchant_admin', false);
        $this->postJson($restore, ['current_password' => self::PASS])->assertOk();
        $this->publicStatus('merchant_admin', true);
        $this->publicStatus('storefront', false);

        $this->putJson(self::URL, ['settings' => ['platform.support_email' => 'support@example.test']])->assertOk();
        $emailEntry = PlatformSettingHistory::query()->where('key', 'platform.support_email')->firstOrFail();
        $this->postJson(self::URL.'/history/'.$emailEntry->id.'/restore')->assertOk();
        $this->publicStatus('merchant_admin', true);
    }

    public function test_failed_checks_share_a_per_admin_limit_across_update_and_restore(): void
    {
        $this->login();
        $this->putJson(self::URL, $this->body(self::ACTIVE))->assertOk();
        $entry = PlatformSettingHistory::query()->firstOrFail();
        for ($i = 0; $i < 5; $i++) {
            $this->putJson(self::URL, $this->body(['enabled' => false], 'incorrect'))->assertUnprocessable();
        }
        $this->postJson(self::URL.'/history/'.$entry->id.'/restore', ['current_password' => self::PASS])
            ->assertStatus(429)->assertHeader('Retry-After');
        $this->publicStatus('merchant_admin', true);
        $this->login();
        $this->putJson(self::URL, $this->body(['enabled' => false]))->assertOk();
        $this->publicStatus('merchant_admin', false);
    }
}
