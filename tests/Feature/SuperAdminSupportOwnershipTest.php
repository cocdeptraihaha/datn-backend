<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\OwnershipTransfer;
use App\Models\Plan;
use App\Models\Subscription;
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

    public function test_support_tickets_are_isolated_by_shop_audited_and_announcements_do_not_duplicate(): void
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

        $announcement = $this->postJson('http://platform.localhost/api/superadmin/announcements', [
            'title' => 'Bảo trì tối nay',
            'body' => 'Hệ thống bảo trì 23h.',
            'audience_type' => 'tenants',
            'audience_ids' => [$tenantA->id],
            'channel' => 'email_simulated',
        ])->assertCreated()->json('data.id');

        $this->postJson("http://platform.localhost/api/superadmin/announcements/{$announcement}/publish")
            ->assertOk()->assertJsonPath('data.delivered', 1)->assertJsonPath('data.skipped', 0);
        $this->postJson("http://platform.localhost/api/superadmin/announcements/{$announcement}/publish")
            ->assertOk()->assertJsonPath('data.delivered', 0)->assertJsonPath('data.skipped', 1);
        $this->assertSame(1, AnnouncementDelivery::query()->where('announcement_id', $announcement)->count());

        Sanctum::actingAs($ownerA);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson($this->adminUrl('admin/announcements'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Bảo trì tối nay');

        Sanctum::actingAs($ownerB);
        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $this->getJson($this->adminUrl('admin/announcements'))->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/announcements/{$announcement}/revoke")
            ->assertOk()->assertJsonPath('data.status', 'revoked');

        Sanctum::actingAs($ownerA);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson($this->adminUrl('admin/announcements'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(1, SupportTicket::query()->where('id', $ticketA)->count());
    }

    public function test_ownership_transfer_previews_impact_validates_and_rolls_back_on_failure(): void
    {
        $owner = User::factory()->create(['email' => 'old.owner@example.test']);
        $target = User::factory()->create(['email' => 'new.owner@example.test']);
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);

        $tenantA = $this->makeTenant('transfer-a');
        $tenantC = $this->makeTenant('transfer-c');
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenantA->id, 'role' => 'owner']);
        UserTenant::create(['user_id' => $target->id, 'tenant_id' => $tenantA->id, 'role' => 'staff']);
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenantC->id, 'role' => 'owner']);

        $subA = Subscription::create(['tenant_id' => $tenantA->id, 'user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        $subC = Subscription::create(['tenant_id' => $tenantC->id, 'user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);

        Sanctum::actingAs($superadmin);
        $preview = $this->getJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/transfer-owner/preview?target_user_id={$target->id}")
            ->assertOk();
        $preview->assertJsonPath('data.current_owner.id', $owner->id);
        $preview->assertJsonPath('data.new_owner.id', $target->id);
        $this->assertContains($subA->id, $preview->json('data.impact.subscriptions_moved'));

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/transfer-owner", [
            'target_user_id' => $target->id,
            'target_email' => $target->email,
            'confirm' => false,
            'reason' => 'Chủ cũ nghỉ',
        ])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->assertSame('owner', UserTenant::query()->where('tenant_id', $tenantA->id)->where('user_id', $owner->id)->value('role'));

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/transfer-owner", [
            'target_user_id' => $target->id,
            'target_email' => 'wrong@example.test',
            'confirm' => true,
            'reason' => 'Chủ cũ nghỉ',
        ])->assertStatus(422)->assertJsonValidationErrors('target_email');

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/transfer-owner", [
            'target_user_id' => $target->id,
            'target_email' => $target->email,
            'confirm' => true,
            'reason' => 'Chủ cũ nghỉ',
        ])->assertOk();

        $this->assertSame('admin', UserTenant::query()->where('tenant_id', $tenantA->id)->where('user_id', $owner->id)->value('role'));
        $this->assertSame('owner', UserTenant::query()->where('tenant_id', $tenantA->id)->where('user_id', $target->id)->value('role'));
        $this->assertSame(1, UserTenant::query()->where('tenant_id', $tenantA->id)->where('role', 'owner')->count());
        $this->assertSame($target->id, $subA->fresh()->user_id);
        $this->assertSame($owner->id, $subC->fresh()->user_id);
        $this->assertSame('owner', UserTenant::query()->where('tenant_id', $tenantC->id)->where('user_id', $owner->id)->value('role'));

        $transfer = OwnershipTransfer::query()->sole();
        $this->assertSame($owner->id, $transfer->from_user_id);
        $this->assertSame($target->id, $transfer->to_user_id);
        $this->assertArrayHasKey('evidence', $transfer->impact);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tenant.owner_transferred', 'target_id' => $tenantA->id, 'status' => 'success']);
    }

    public function test_scheduled_announcements_deliver_idempotently_when_due(): void
    {
        $tenantA = $this->makeTenant('sched-a');
        $tenantB = $this->makeTenant('sched-b');
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);

        $created = $this->postJson('http://platform.localhost/api/superadmin/announcements', [
            'title' => 'Thông báo theo lịch',
            'body' => 'Nội dung lên lịch.',
            'audience_type' => 'tenants',
            'audience_ids' => [$tenantA->id],
            'channel' => 'in_app',
            'scheduled_at' => now()->addHour()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('data.status', 'scheduled');
        $announcementId = $created->json('data.id');

        $this->artisan('announcements:publish-due')->assertSuccessful();
        $this->assertSame('scheduled', Announcement::query()->find($announcementId)->status);
        $this->assertSame(0, AnnouncementDelivery::query()->where('announcement_id', $announcementId)->count());

        $this->travel(2)->hours();
        $this->artisan('announcements:publish-due')->assertSuccessful();

        $this->assertSame('published', Announcement::query()->find($announcementId)->status);
        $this->assertSame(1, AnnouncementDelivery::query()->where('announcement_id', $announcementId)->count());
        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcementId,
            'tenant_id' => $tenantA->id,
            'status' => 'sent',
        ]);
        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcementId,
            'tenant_id' => $tenantB->id,
        ]);

        $this->artisan('announcements:publish-due')->assertSuccessful();
        $this->assertSame(1, AnnouncementDelivery::query()->where('announcement_id', $announcementId)->count());

        $this->getJson("http://platform.localhost/api/superadmin/announcements/{$announcementId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.deliveries_count', 1);
    }

    public function test_realtime_channels_are_tenant_scoped(): void
    {
        $tenant = $this->makeTenant('ws-a');
        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'owner',
        ]);

        Sanctum::actingAs($user);

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'secret',
                'secret' => 'secret',
                'app_id' => 'app',
                'options' => [
                    'host' => 'localhost',
                    'port' => 8085,
                    'scheme' => 'http',
                    'useTLS' => false,
                ],
            ],
        ]);

        $url = 'http://localhost/api/admin/realtime/announcements';

        $this->withHeader('X-Tenant-Id', (string) $tenant->id)
            ->getJson($url.'?socket_id=123.456&channel_name=private-merchant.ws-a.announcements')
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $other = $this->makeTenant('ws-b');
        $this->withHeader('X-Tenant-Id', (string) $other->id)
            ->getJson($url.'?socket_id=123.456&channel_name=private-merchant.ws-a.announcements')
            ->assertForbidden();

        $this->withHeader('X-Tenant-Id', (string) $tenant->id)
            ->getJson($url.'?socket_id=123.456&channel_name=private-merchant.ws-a.orders')
            ->assertForbidden();

        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($url.'?socket_id=123.456&channel_name=private-merchant.ws-b.announcements')
            ->assertForbidden();

        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson('http://localhost/api/admin/realtime/orders?socket_id=123.456&channel_name=private-merchant.ws-a.orders')
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }
}
