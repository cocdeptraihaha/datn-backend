<?php

namespace Tests\Feature\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\CreatesPlatformTenants;
use Tests\TestCase;

class SuperAdminContractTest extends TestCase
{
    use AssertsJsonShape, CreatesPlatformTenants, RefreshDatabase;

    private const BASE = '/api/superadmin';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.bootstrappers' => [],
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($admin);
    }

    private function url(string $path): string
    {
        return 'http://platform.localhost'.self::BASE.'/'.$path;
    }

    public function test_tenant_status_update_returns_the_tenant_in_data(): void
    {
        $this->makeTenant(['id' => 'shopthree', 'status' => 'active']);

        $response = $this->putJson($this->url('tenants/shopthree/status'), [
            'status' => 'suspended',
        ])->assertOk();

        $response->assertJsonPath('message', 'Tenant status updated to suspended.');
        $response->assertJsonPath('data.status', 'suspended');
    }

    public function test_tenant_status_must_be_active_or_suspended(): void
    {
        $this->makeTenant(['id' => 'shopfail', 'status' => 'active']);

        $this->putJson($this->url('tenants/shopfail/status'), ['status' => 'weird'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }
}
