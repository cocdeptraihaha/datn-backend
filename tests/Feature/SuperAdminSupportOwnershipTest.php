<?php

namespace Tests\Feature;

use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminSupportOwnershipTest extends TestCase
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

    private function makeTenant(string $id): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => 'active']));
    }

    private function adminUrl(string $path): string
    {
        return 'http://localhost/api/'.$path;
    }

    public function test_support_tickets_are_isolated_by_shop_and_shop_receives_replies(): void
    {
        $tenantA = $this->makeTenant('support-a');
        $tenantB = $this->makeTenant('support-b');
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();
        UserTenant::create(['user_id' => $ownerA->id, 'tenant_id' => $tenantA->id, 'role' => 'owner']);
        UserTenant::create(['user_id' => $ownerB->id, 'tenant_id' => $tenantB->id, 'role' => 'owner']);
        $supportUser = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_support']);
        $superadmin = User::factory()->create(['is_super_admin' => true]);

        Sanctum::actingAs($ownerA);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $ticketA = $this->postJson($this->adminUrl('admin/support-tickets'), [
            'subject' => 'Lỗi thanh toán shop A',
            'body' => 'Khách báo không hiện QR.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($ownerB);
        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $ticketB = $this->postJson($this->adminUrl('admin/support-tickets'), [
            'subject' => 'Lỗi shop B',
            'body' => 'Nội dung shop B.',
        ])->assertCreated()->json('data.id');

        $this->getJson($this->adminUrl("admin/support-tickets/{$ticketA}"))->assertNotFound();
        $this->assertNotSame($ticketA, $ticketB);

        Sanctum::actingAs($superadmin);
        $this->getJson('http://platform.localhost/api/superadmin/support-tickets?status=open')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('http://platform.localhost/api/superadmin/dashboard?extended=1')
            ->assertOk()->assertJsonPath('data.support.open_tickets', 2);

        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/assign", [
            'assigned_to' => $supportUser->id,
        ])->assertOk()->assertJsonPath('data.assigned_to', $supportUser->id);

        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/messages", [
            'body' => 'Ghi chú nội bộ',
            'is_internal' => true,
        ])->assertOk();
        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/messages", [
            'body' => 'Đã kiểm tra, shop vui lòng thử lại.',
        ])->assertOk();

        Sanctum::actingAs($ownerA);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $detail = $this->getJson($this->adminUrl("admin/support-tickets/{$ticketA}"))->assertOk();
        $this->assertCount(2, $detail->json('data.messages'));
        $this->assertStringNotContainsString('Ghi chú nội bộ', json_encode($detail->json('data')));

        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/close")->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $resolvedAt = SupportTicket::findOrFail($ticketA)->resolved_at->toIso8601String();

        foreach ([false, true] as $isInternal) {
            $response = $this->postJson(
                "http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/messages",
                [
                    'body' => 'Message on closed ticket',
                    'is_internal' => $isInternal,
                ]
            );

            $response->assertOk()
                ->assertJsonPath('data.status', 'closed')
                ->assertJsonPath('data.resolved_at', $resolvedAt);
        }

        Sanctum::actingAs($ownerA);

        $response = $this->withHeader('X-Tenant-Id', $tenantA->id)
            ->postJson(
                $this->adminUrl("admin/support-tickets/{$ticketA}/messages"),
                [
                    'body' => 'Owner reply on closed ticket',
                ]
            );

        $response->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.resolved_at', null);

        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("http://platform.localhost/api/superadmin/support-tickets/{$ticketA}/reopen")->assertOk()
            ->assertJsonPath('data.status', 'open');
        $this->assertSame(1, SupportTicket::query()->where('id', $ticketA)->count());
    }
}
