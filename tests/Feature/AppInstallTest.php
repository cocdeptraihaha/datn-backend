<?php

namespace Tests\Feature;

use App\Models\App;
use App\Models\AppInstallation;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AppInstallTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(): string
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));

        return $tenant->id;
    }

    private function makeApp(array $overrides = []): App
    {
        return App::create($overrides + [
            'name' => 'Installable App',
            'client_id' => 'install-client',
            'client_secret' => 'install-secret-value',
            'scopes' => 'read',
            'redirect_uri' => 'https://install.example.test/callback',
            'is_active' => true,
        ]);
    }

    private function installUrl(): string
    {
        return 'http://localhost/api/apps/install';
    }

    public function test_active_app_installs_and_keeps_secret_out_of_response(): void
    {
        $tenantId = $this->makeTenant();
        $app = $this->makeApp();

        $response = $this->postJson($this->installUrl(), [
            'client_id' => 'install-client',
            'client_secret' => 'install-secret-value',
            'tenant_id' => $tenantId,
        ])->assertOk();

        $response->assertJsonPath('data.app_id', $app->id);
        $response->assertJsonPath('data.tenant_id', $tenantId);
        $this->assertNotEmpty($response->json('meta.access_token'));
        $this->assertStringNotContainsString('install-secret-value', $response->getContent());

        $installation = AppInstallation::query()->where('app_id', $app->id)->where('tenant_id', $tenantId)->firstOrFail();
        $this->assertSame(hash('sha256', $response->json('meta.access_token')), $installation->access_token);
    }

    public function test_unknown_app_and_wrong_secret_return_generic_unauthorized(): void
    {
        $tenantId = $this->makeTenant();
        $app = $this->makeApp();

        $this->postJson($this->installUrl(), [
            'client_id' => 'missing-client',
            'client_secret' => 'whatever-secret',
            'tenant_id' => $tenantId,
        ])->assertUnauthorized()->assertExactJson(['message' => 'Invalid client credentials']);

        $wrongSecret = $this->postJson($this->installUrl(), [
            'client_id' => 'install-client',
            'client_secret' => 'wrong-secret',
            'tenant_id' => $tenantId,
        ])->assertUnauthorized()->assertExactJson(['message' => 'Invalid client credentials']);

        $this->assertStringNotContainsString('install-secret-value', $wrongSecret->getContent());
        $this->assertSame(0, AppInstallation::query()->where('app_id', $app->id)->count());
    }

    public function test_inactive_app_is_blocked_and_wrong_secret_does_not_reveal_status(): void
    {
        $tenantId = $this->makeTenant();
        $app = $this->makeApp(['is_active' => false]);

        $this->postJson($this->installUrl(), [
            'client_id' => 'install-client',
            'client_secret' => 'install-secret-value',
            'tenant_id' => $tenantId,
        ])->assertForbidden()->assertJsonPath('message', 'App is inactive');

        $this->postJson($this->installUrl(), [
            'client_id' => 'install-client',
            'client_secret' => 'wrong-secret',
            'tenant_id' => $tenantId,
        ])->assertUnauthorized()->assertExactJson(['message' => 'Invalid client credentials']);

        $this->assertSame(0, AppInstallation::query()->where('app_id', $app->id)->count());
    }
}
