<?php

namespace Tests\Feature;

use App\Models\PlatformSettingHistory;
use App\Models\User;
use App\Services\Platform\PlatformSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformSupportContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.frontend_url' => 'http://localhost:3000',
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);
    }

    public function test_public_contact_only_exposes_configured_email_without_caching(): void
    {
        $url = 'http://localhost/api/platform/support-contact';
        $response = $this->getJson($url)
            ->assertOk()
            ->assertExactJson(['support_email' => 'support@tenantify.local']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $actor = User::factory()->create(['is_super_admin' => true]);
        app(PlatformSettingsService::class)->update([
            'platform.support_email' => 'help@example.com',
            'platform.maintenance' => [
                'enabled' => true,
                'scopes' => ['storefront'],
                'message' => 'Maintenance information',
            ],
        ], $actor);

        $this->getJson($url)->assertOk()->assertExactJson(['support_email' => 'help@example.com']);
        $this->getJson('http://platform.localhost/api/platform/support-contact')
            ->assertOk()->assertExactJson(['support_email' => 'help@example.com']);
    }

    public function test_only_authorized_settings_update_changes_contact_and_leaves_maintenance_unchanged(): void
    {
        $settings = 'http://platform.localhost/api/superadmin/settings';
        $change = ['settings' => ['platform.support_email' => 'help@example.com']];

        $this->putJson($settings, $change)->assertUnauthorized();
        $actor = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($actor);
        $this->putJson($settings, $change)->assertOk();
        $this->getJson('http://localhost/api/platform/support-contact')->assertExactJson(['support_email' => 'help@example.com']);
        $this->assertFalse(app(PlatformSettingsService::class)->maintenanceEnabledFor('storefront'));
        $this->assertSame(1, PlatformSettingHistory::query()->where('key', 'platform.support_email')->count());
        $this->assertSame(0, PlatformSettingHistory::query()->where('key', 'platform.maintenance')->count());
        $this->putJson($settings, ['settings' => ['platform.support_email' => 'not-an-email']])->assertUnprocessable();
        $this->assertSame('help@example.com', app(PlatformSettingsService::class)->supportEmail());
    }
}
