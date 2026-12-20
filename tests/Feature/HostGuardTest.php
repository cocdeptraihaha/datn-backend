<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class HostGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);
    }

    public function test_assigned_active_and_suspended_domains_are_known_without_shop_details(): void
    {
        $this->makeTenant('guard-active', 'active', 'guard-active.localhost', 'Cửa hàng Bí Mật');
        $this->makeTenant('guard-paused', 'suspended', 'guard-paused.localhost', 'Cửa hàng Tạm Dừng');

        $active = $this->get('http://localhost/api/host-guard?host=guard-active.localhost')
            ->assertNoContent(204);

        $active->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('', $active->getContent());

        $this->get('http://localhost/api/host-guard?host=guard-paused.localhost')
            ->assertNoContent(204);

        $this->get('http://localhost/api/host-guard?host=GUARD-ACTIVE.LOCALHOST.')
            ->assertNoContent(204);
    }

    public function test_unknown_unassigned_pending_reserved_and_invalid_hosts_are_unknown(): void
    {
        $this->makeTenant('guard-pool', 'pool', 'guard-pool.localhost');
        $this->makeTenant('guard-provisioning', 'provisioning', 'guard-provisioning.localhost');
        $this->makeTenant('guard-reserved', 'active', 'api.localhost');

        $pending = $this->makeTenant('guard-pending', 'active', null);
        $pending->domainRequests()->create([
            'domain' => 'pending.example.com',
            'kind' => 'custom',
            'status' => 'pending',
        ]);

        foreach ([
            'guard-pool.localhost',
            'guard-provisioning.localhost',
            'api.localhost',
            'pending.example.com',
            'ghost.localhost',
            'guard-active.localhost:3000',
            'not a host',
            '',
        ] as $host) {
            $response = $this->get('http://localhost/api/host-guard?host='.urlencode($host))
                ->assertStatus(404);

            $response->assertHeader('Cache-Control', 'no-store, private');
            $this->assertSame('', $response->getContent());
        }

        $this->get('http://localhost/api/host-guard')->assertStatus(404);
    }

    public function test_check_endpoint_is_not_available_on_tenant_hosts(): void
    {
        $this->makeTenant('guard-shop', 'active', 'guard-shop.localhost');

        $this->get('http://guard-shop.localhost/api/host-guard?host=guard-shop.localhost')
            ->assertStatus(404);

        $this->get('http://127.0.0.1/api/host-guard?host=guard-shop.localhost')
            ->assertNoContent(204);
    }

    public function test_check_endpoint_is_rate_limited(): void
    {
        $this->makeTenant('guard-throttle', 'active', 'guard-throttle.localhost');

        for ($i = 0; $i < 120; $i++) {
            $this->get('http://localhost/api/host-guard?host=guard-throttle.localhost')
                ->assertNoContent(204);
        }

        $this->get('http://localhost/api/host-guard?host=guard-throttle.localhost')
            ->assertStatus(429)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    private function makeTenant(string $id, string $status, ?string $domain, ?string $name = null): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => $status,
            'store_name' => $name ?? 'Cửa hàng '.$id,
        ]));

        if ($domain !== null) {
            $tenant->domains()->create(['domain' => $domain]);
        }

        return $tenant;
    }
}
