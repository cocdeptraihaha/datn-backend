<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class SupportAccessWorkspaceTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);
    }

    private function makeTenant(string $id, string $name): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => 'active',
            'store_name' => $name,
        ]));
    }

    private function startWorkspaceSession(User $actor, Tenant $tenant, int $minutes = 5): int
    {
        Sanctum::actingAs($actor);

        return (int) $this->postJson('http://platform.localhost/api/superadmin/support-access', [
            'tenant_id' => $tenant->id,
            'reason' => 'Kiểm tra workspace hỗ trợ',
            'duration_minutes' => $minutes,
        ])->assertCreated()->json('data.id');
    }

    public function test_workspace_returns_limited_readonly_sample_for_owned_active_session_and_audits(): void
    {
        $tenantA = $this->makeTenant('ws-a', 'Shop A');
        $tenantB = $this->makeTenant('ws-b', 'Shop B');
        $supportOwner = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_support']);
        $otherSupport = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_support']);
        $viewer = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_viewer']);

        $tenantA->run(function (): void {
            for ($i = 1; $i <= 15; $i++) {
                Product::create([
                    'name' => 'SP '.$i,
                    'slug' => 'sp-ws-'.$i,
                    'base_price' => 10000,
                    'is_active' => true,
                ]);
            }
            for ($i = 1; $i <= 12; $i++) {
                Order::create([
                    'order_number' => 'WS-ORD-'.$i,
                    'customer_name' => 'Khách '.$i,
                    'customer_phone' => '09000000'.$i,
                    'shipping_address' => ['address' => 'Địa chỉ '.$i],
                    'payment_method' => 'cod',
                    'subtotal' => 50000,
                    'grand_total' => 50000,
                ]);
            }
        });

        $sessionA = $this->startWorkspaceSession($supportOwner, $tenantA, 5);
        $sessionB = $this->startWorkspaceSession($supportOwner, $tenantB, 5);

        Sanctum::actingAs($supportOwner);
        $response = $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionA}/workspace")
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $tenantA->id)
            ->assertJsonPath('data.tenant.store_name', 'Shop A')
            ->assertJsonPath('data.tenant.status', 'active')
            ->assertJsonStructure([
                'data' => [
                    'tenant' => ['id', 'store_name', 'status'],
                    'products' => [['id', 'name']],
                    'orders' => [['id', 'status']],
                    'expires_at',
                ],
            ]);

        $products = $response->json('data.products');
        $orders = $response->json('data.orders');
        $this->assertCount(10, $products);
        $this->assertCount(10, $orders);
        $this->assertStringNotContainsString('token', strtolower(json_encode($response->json())));
        $this->assertDatabaseHas('support_access_sessions', ['id' => $sessionA, 'actions_count' => 1]);

        $audit = AuditLog::query()->where('action', 'support_access.workspace_read')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('success', $audit->status);
        $this->assertSame($supportOwner->id, (int) $audit->actor_id);
        $this->assertSame($tenantA->id, $audit->target_id);
        $this->assertSame($sessionA, $audit->metadata['support_session_id']);

        // Đúng phạm vi shop B.
        $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionB}/workspace")
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $tenantB->id)
            ->assertJsonPath('data.tenant.store_name', 'Shop B');

        // Nhân sự khác không dùng được phiên của chủ phiên.
        Sanctum::actingAs($otherSupport);
        $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionA}/workspace")
            ->assertForbidden()->assertJsonPath('code', 'support_access_forbidden');

        $denied = AuditLog::query()->where('action', 'support_access.workspace_denied')->latest('id')->first();
        $this->assertNotNull($denied);
        $this->assertSame('denied', $denied->status);
        $this->assertSame($otherSupport->id, (int) $denied->actor_id);
        $this->assertSame($sessionA, $denied->metadata['support_session_id']);

        // Thiếu permission support.access bị middleware từ chối và ghi audit denied.
        Sanctum::actingAs($viewer);
        $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionA}/workspace")
            ->assertForbidden()->assertJsonPath('required_permission', 'support.access');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'permission.denied',
            'status' => 'denied',
            'actor_id' => $viewer->id,
        ]);

        // Hết hạn -> 403 và audit denied.
        $this->travel(6)->minutes();
        Sanctum::actingAs($supportOwner);
        $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionA}/workspace")
            ->assertForbidden()->assertJsonPath('code', 'support_access_expired');
        $this->assertSame(
            2,
            AuditLog::query()->where('action', 'support_access.workspace_denied')->where('status', 'denied')->count()
        );

        // Phiên đã kết thúc -> 403 và audit denied.
        $sessionEnded = $this->startWorkspaceSession($supportOwner, $tenantA, 30);
        Sanctum::actingAs($supportOwner);
        $this->postJson("http://platform.localhost/api/superadmin/support-access/{$sessionEnded}/end")
            ->assertOk();
        $this->getJson("http://platform.localhost/api/superadmin/support-access/{$sessionEnded}/workspace")
            ->assertForbidden()->assertJsonPath('code', 'support_access_expired');
        $this->assertSame(
            3,
            AuditLog::query()->where('action', 'support_access.workspace_denied')->where('status', 'denied')->count()
        );
    }
}
