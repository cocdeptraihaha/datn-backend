<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankHubConnection;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantStatusHistory;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\DomainService;
use App\Services\Platform\PlatformStatsService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class SuperAdminTenantLifecycleTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.frontend_url' => 'http://localhost:3000',
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);
    }

    public function test_manual_tenant_creation_claims_pool_assigns_owner_plan_and_hides_unassigned_pool(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);
        Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'poolmanual1', 'status' => 'pool', 'store_name' => 'Pool']));
        Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'poolhidden1', 'status' => 'pool', 'store_name' => 'Hidden']));
        Sanctum::actingAs($superadmin);

        $response = $this->postJson('http://platform.localhost/api/superadmin/tenants', [
            'store_name' => 'Shop A',
            'slug' => 'shop-a',
            'owner_user_id' => $owner->id,
            'plan_id' => $plan->id,
        ])->assertCreated();

        $response->assertJsonPath('data.id', 'poolmanual1');
        $response->assertJsonPath('data.status', 'active');
        $response->assertJsonPath('meta.store_url', 'http://shop-a.localhost:3000');

        $this->assertDatabaseHas('user_tenants', ['user_id' => $owner->id, 'tenant_id' => 'poolmanual1', 'role' => 'owner']);
        $this->assertDatabaseHas('subscriptions', ['tenant_id' => 'poolmanual1', 'plan_id' => $plan->id, 'status' => 'active', 'user_id' => $owner->id]);
        $this->assertDatabaseHas('tenant_domains', ['tenant_id' => 'poolmanual1', 'domain' => 'shop-a.localhost', 'kind' => 'subdomain', 'status' => 'verified']);
        $this->assertSame(1, TenantStatusHistory::query()->where('tenant_id', 'poolmanual1')->count());

        $this->getJson('http://platform.localhost/api/superadmin/tenants?per_page=50')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', 'poolmanual1');
    }

    public function test_manual_creation_store_url_uses_frontend_url_scheme(): void
    {
        config(['app.frontend_url' => 'https://tenantify.id.vn']);

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'poolhttps01', 'status' => 'pool', 'store_name' => 'Pool']));
        Sanctum::actingAs($superadmin);

        $this->postJson('http://platform.localhost/api/superadmin/tenants', [
            'store_name' => 'Shop HTTPS',
            'slug' => 'shop-https',
            'owner_user_id' => $owner->id,
        ])->assertCreated()->assertJsonPath('meta.store_url', 'https://shop-https.localhost');
    }

    public function test_manual_creation_store_url_uses_public_domain_when_frontend_url_is_default(): void
    {
        config([
            'app.frontend_url' => 'http://localhost:3000',
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.platform_domain' => 'platform.tenantify.id.vn',
            'tenancy.api_domain' => 'api.tenantify.id.vn',
            'tenancy.central_domains' => [
                'tenantify.id.vn',
                'platform.tenantify.id.vn',
                'api.tenantify.id.vn',
                '127.0.0.1',
            ],
        ]);

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'poolpublic02', 'status' => 'pool', 'store_name' => 'Pool']));
        Sanctum::actingAs($superadmin);

        $this->withHeader('X-Forwarded-Host', 'attacker.example')
            ->postJson('http://platform.tenantify.id.vn/api/superadmin/tenants', [
                'store_name' => 'Shop Public',
                'slug' => 'shop-public',
                'owner_user_id' => $owner->id,
            ])->assertCreated()
            ->assertJsonPath('data.id', 'poolpublic02')
            ->assertJsonPath('meta.store_url', 'https://shop-public.tenantify.id.vn');
    }

    public function test_duplicate_slug_does_not_leave_a_partial_tenant(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        Event::fakeFor(function () {
            $existing = TenantFactory::new()->create(['id' => 'taken-tenant', 'status' => 'active']);
            $existing->domains()->create(['domain' => 'taken.localhost']);
            TenantFactory::new()->create(['id' => 'poolstill', 'status' => 'pool', 'store_name' => 'Pool']);
        });
        Sanctum::actingAs($superadmin);

        $this->postJson('http://platform.localhost/api/superadmin/tenants', [
            'store_name' => 'Trùng',
            'slug' => 'taken',
            'owner_user_id' => $owner->id,
        ])->assertStatus(422)->assertJsonValidationErrors('domain');

        $this->assertSame('pool', Tenant::query()->find('poolstill')->status);
        $this->assertSame(0, UserTenant::query()->where('user_id', $owner->id)->count());
        $this->assertSame(2, Tenant::query()->count());
    }

    public function test_reserved_central_slug_is_rejected_before_provisioning(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $owner = User::factory()->create();
        $pool = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'reservedpool02', 'status' => 'pool']));
        Sanctum::actingAs($superadmin);

        foreach (['platform', 'api', 'ipn-sandbox', 'www'] as $slug) {
            $this->postJson('http://platform.localhost/api/superadmin/tenants', [
                'store_name' => 'Reserved',
                'slug' => $slug,
                'owner_user_id' => $owner->id,
            ])->assertStatus(422)->assertJsonValidationErrors('slug');
        }

        $this->assertSame('pool', $pool->fresh()->status);
        $this->assertSame(0, UserTenant::query()->where('user_id', $owner->id)->count());
        $this->assertDatabaseMissing('domains', ['domain' => 'platform.localhost']);
    }

    public function test_suspended_tenant_blocks_writes_keeps_reads_support_ticket_and_restores_without_data_loss(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'shopsuspend', 'status' => 'active', 'store_name' => 'Shop S']));
        $tenant->domains()->create(['domain' => 'shopsuspend.localhost']);
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        $superadmin = User::factory()->create(['is_super_admin' => true]);

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
            'reason' => 'Vi phạm điều khoản',
        ])->assertOk()
            ->assertJsonPath('message', 'Tenant status updated to suspended.')
            ->assertJsonPath('data.status', 'suspended');

        $tenant->refresh();
        $this->assertNotNull($tenant->suspended_at);
        $this->assertSame('Vi phạm điều khoản', $tenant->suspension_reason);
        $this->assertSame(1, TenantStatusHistory::query()->where('tenant_id', $tenant->id)->count());

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()
            ->assertJsonPath('data.tenant_status', 'suspended')
            ->assertJsonPath('data.suspension_reason', 'Vi phạm điều khoản')
            ->assertJsonPath('data.can_write', false)
            ->assertJsonPath('data.support_email', 'support@tenantify.local');

        $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Không được tạo',
            'variants' => [['sku' => 'BLOCK-1', 'price' => 1000]],
        ])->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');

        $this->postJson($this->adminUrl('admin/support-tickets'), [
            'subject' => 'Cần hỗ trợ mở lại',
            'body' => 'Cửa hàng đang bị khóa.',
        ])->assertCreated()->assertJsonPath('data.status', 'open');

        $this->postJson($this->tenantUrl('shopsuspend.localhost', 'checkout/quote'), ['session_id' => 'abc'])
            ->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');

        $this->getJson($this->tenantUrl('shopsuspend.localhost', 'products'))->assertOk();

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');

        Sanctum::actingAs($owner);
        $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Sản phẩm sau mở khóa',
            'variants' => [['sku' => 'REOPEN-1', 'price' => 1000]],
        ])->assertCreated();

        $this->assertSame(2, TenantStatusHistory::query()->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('domains', ['tenant_id' => $tenant->id, 'domain' => 'shopsuspend.localhost']);
        $listed = app(DomainService::class)->listForTenant($tenant->fresh());
        $this->assertNotEmpty($listed);
        $this->assertDatabaseHas('tenant_domains', ['tenant_id' => $tenant->id, 'domain' => 'shopsuspend.localhost']);
    }

    public function test_dashboard_separates_shop_status_from_subscription_status_and_shares_counts_with_widget_service(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);

        $a = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'dash-a', 'status' => 'active']));
        $b = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'dash-b', 'status' => 'active']));
        $c = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'dash-c', 'status' => 'suspended']));
        Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'dash-pool', 'status' => 'pool']));

        Subscription::create(['tenant_id' => $a->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()->subDays(2), 'ends_at' => now()->addDays(20)]);
        Subscription::create(['tenant_id' => $b->id, 'plan_id' => $plan->id, 'status' => 'trialing', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(7), 'trial_ends_at' => now()->addDays(7)]);
        Subscription::create(['tenant_id' => $c->id, 'plan_id' => $plan->id, 'status' => 'expired', 'starts_at' => now()->subDays(40), 'ends_at' => now()->subDay()]);

        Sanctum::actingAs($superadmin);
        $response = $this->getJson('http://platform.localhost/api/superadmin/dashboard?extended=1')->assertOk();

        $response->assertJsonPath('data.metrics.total_tenants', 3);
        $response->assertJsonPath('data.metrics.active_tenants', 2);
        $response->assertJsonPath('data.metrics.suspended_tenants', 1);
        $response->assertJsonPath('data.metrics.trialing_tenants', 1);
        $response->assertJsonPath('data.metrics.expired_tenants', 1);
        $response->assertJsonPath('data.metrics.paid_active_tenants', 1);
        $response->assertJsonStructure(['data' => ['period' => ['from', 'to', 'timezone'], 'subscription_status', 'growth', 'alerts', 'support', 'commerce', 'data_quality']]);

        $this->assertSame(2, app(PlatformStatsService::class)->activeTenantsCount());
        $this->assertSame(100000.0, app(PlatformStatsService::class)->mrr());
    }

    public function test_settings_mask_secrets_validate_restore_maintenance_and_test_email(): void
    {
        Mail::fake();
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'maint-shop', 'status' => 'active']));
        $tenant->domains()->create(['domain' => 'maint-shop.localhost']);
        Sanctum::actingAs($superadmin);

        $updated = $this->putJson('http://platform.localhost/api/superadmin/settings', [
            'settings' => [
                'platform.name' => 'Tenantify VN',
                'platform.support_email' => 'help@example.test',
                'platform.test_secret' => 'top-secret-value',
                'platform.maintenance' => ['enabled' => true, 'scopes' => ['storefront'], 'message' => 'Bảo trì thử nghiệm'],
            ],
            'reason' => 'Cập nhật cấu hình demo',
        ])->assertOk()
            ->assertJsonPath('data.maintenance.enabled', true);

        $settings = $updated->json('data.settings');
        $this->assertSame('********', $settings['platform.test_secret']['value']);
        $this->assertTrue($settings['platform.test_secret']['has_value']);
        $this->assertSame('Tenantify VN', $settings['platform.name']['value']);

        $stored = PlatformSetting::query()->where('key', 'platform.test_secret')->first();
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('top-secret-value', json_encode($stored->value));

        $audit = AuditLog::query()->where('action', 'settings.updated')->latest('id')->first();
        $this->assertSame('********', $audit->changes['platform.test_secret']);
        $this->assertStringNotContainsString('top-secret-value', json_encode($audit->changes));

        $this->putJson('http://platform.localhost/api/superadmin/settings', ['settings' => ['platform.support_email' => 'not-an-email']])
            ->assertStatus(422)->assertJsonValidationErrors(['settings.platform.support_email']);
        $this->putJson('http://platform.localhost/api/superadmin/settings', ['settings' => ['unknown.key' => 'x']])
            ->assertStatus(422)->assertJsonValidationErrors(['settings.unknown.key']);

        $this->getJson('http://platform.localhost/api/superadmin/dashboard')->assertOk();
        $this->getJson('http://maint-shop.localhost/api/tenant-info')->assertStatus(503)->assertJsonPath('code', 'maintenance');

        $history = $this->getJson('http://platform.localhost/api/superadmin/settings/history')->assertOk();
        $nameEntry = collect($history->json('data'))->first(fn ($entry) => $entry['key'] === 'platform.name' && $entry['new_value'] === 'Tenantify VN');
        $this->assertNotNull($nameEntry);
        $this->assertSame('Tenantify', $nameEntry['old_value']);

        $restored = $this->postJson("http://platform.localhost/api/superadmin/settings/history/{$nameEntry['id']}/restore")
            ->assertOk();
        $this->assertSame('Tenantify', $restored->json('data.settings')['platform.name']['value']);

        $this->putJson('http://platform.localhost/api/superadmin/settings', [
            'settings' => ['platform.maintenance' => ['enabled' => false, 'scopes' => ['storefront'], 'message' => 'Bảo trì']],
        ])->assertOk();
        $this->getJson('http://maint-shop.localhost/api/tenant-info')->assertOk();

        $this->postJson('http://platform.localhost/api/superadmin/settings/test-email', ['email' => 'ops@example.test'])
            ->assertOk();
        $this->postJson('http://platform.localhost/api/superadmin/settings/test-email', ['email' => 'bad-email'])
            ->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.test_email', 'status' => 'success']);
    }

    public function test_scheduled_suspension_expiry_lifts_only_expired_tenants_idempotently(): void
    {
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'suspend-until', 'status' => 'active']));
        $permanent = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'suspend-forever', 'status' => 'active']));

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
            'reason' => 'Tạm dừng 1 giờ',
            'suspension_until' => now()->addHour()->toIso8601String(),
        ])->assertOk();
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$permanent->id}/status", [
            'status' => 'suspended',
            'reason' => 'Tạm dừng không thời hạn',
        ])->assertOk();

        $this->assertNotNull($tenant->fresh()->suspension_until);
        $this->assertSame(1, TenantStatusHistory::query()->where('tenant_id', $tenant->id)->count());

        $this->travel(2)->hours();
        $this->artisan('tenants:lift-expired-suspensions')->assertSuccessful();

        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertNull($tenant->suspension_until);
        $this->assertNull($tenant->suspension_reason);
        $this->assertSame(2, TenantStatusHistory::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('suspended', $permanent->fresh()->status);

        $this->artisan('tenants:lift-expired-suspensions')->assertSuccessful();
        $this->assertSame(2, TenantStatusHistory::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('suspended', $permanent->fresh()->status);
    }

    public function test_suspended_storefront_notice_and_old_payment_callback_are_preserved(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'suspend-notice', 'status' => 'active', 'store_name' => 'Shop Tạm Dừng']));
        $tenant->domains()->create(['domain' => 'suspend-notice.localhost']);
        $tenant->forceFill([
            'status' => 'suspended',
            'suspended_at' => now(),
            'suspension_reason' => 'Tạm dừng để kiểm tra',
        ])->save();

        $this->getJson($this->tenantUrl('suspend-notice.localhost', 'storefront-status'))
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.open_for_sales', false)
            ->assertJsonPath('data.notice.code', 'tenant_suspended')
            ->assertJsonPath('data.notice.suspended', true)
            ->assertJsonPath('data.notice.support_email', 'support@tenantify.local')
            ->assertJsonMissingPath('data.notice.reason');

        $this->getJson($this->tenantUrl('suspend-notice.localhost', 'tenant-info'))
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.notice.code', 'tenant_suspended')
            ->assertJsonMissingPath('data.notice.reason');

        $shopInfo = $this->getJson($this->tenantUrl('suspend-notice.localhost', 'shop-info'))->assertOk();
        $shopInfo->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.notice.code', 'tenant_suspended');
        $this->assertStringNotContainsString('Tạm dừng để kiểm tra', json_encode($shopInfo->json()));

        $this->postJson($this->tenantUrl('suspend-notice.localhost', 'checkout/quote'), ['session_id' => 'abc'])
            ->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');

        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'simulation_enabled' => true,
            'client_id' => 'sandbox-id',
            'client_secret' => 'sandbox-secret',
            'ipn_key' => 'sandbox-ipn-key',
        ]]);

        $accountId = Str::uuid()->toString();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => $accountId,
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
        $transferCode = 'BH'.$connection->id.'X0123456789ABCDEF';
        $orderId = null;

        $tenant->run(function () use (&$orderId, $connection, $transferCode): void {
            $order = Order::create([
                'order_number' => 'ORD-SUSPENDED-CALLBACK',
                'customer_name' => 'Checkout Customer',
                'customer_phone' => '0901234567',
                'shipping_address' => ['address' => '1 Test Street'],
                'payment_method' => 'banking',
                'subtotal' => 240000,
                'grand_total' => 240000,
            ]);
            $order->bankHubPayment()->create([
                'transfer_code' => $transferCode,
                'token_hash' => hash('sha256', Str::random(32)),
                'account_xid' => $connection->account_xid,
                'bank_bin' => $connection->bank_bin,
                'bank_name' => $connection->bank_name,
                'account_number' => $connection->account_number,
                'account_holder' => $connection->account_holder,
                'amount_vnd' => 240000,
            ]);
            $orderId = $order->id;
        });

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', [
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'suspended-old-order-tx',
            'amount' => 240000,
            'content' => 'Thanh toan '.$transferCode,
        ], ['Authorization' => 'Apikey sandbox-ipn-key'])
            ->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame('paid', Order::query()->whereKey($orderId)->value('financial_status'));
    }

    public function test_tenant_role_and_status_changes_are_respected_by_existing_session_token(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'role-status-shop', 'status' => 'active']));
        $tenant->domains()->create(['domain' => 'role-status-shop.localhost']);
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        $token = $owner->createToken('browser')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($this->adminUrl('admin/staff'))
            ->assertOk();

        UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $owner->id)
            ->update(['role' => 'staff']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($this->adminUrl('admin/staff'))
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('X-Tenant-Id', $tenant->id)
            ->postJson($this->adminUrl('admin/products'), [
                'name' => 'Sản phẩm hợp lệ',
                'variants' => [['sku' => 'RS-1', 'price' => 1000]],
            ])->assertCreated();

        $tenant->forceFill(['status' => 'suspended', 'suspended_at' => now(), 'suspension_reason' => 'Tạm dừng kiểm tra'])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('X-Tenant-Id', $tenant->id)
            ->postJson($this->adminUrl('admin/products'), [
                'name' => 'Bị chặn khi tạm dừng',
                'variants' => [['sku' => 'RS-2', 'price' => 1000]],
            ])->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');

        $this->withToken($token)
            ->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($this->adminUrl('admin/access-context'))
            ->assertOk()->assertJsonPath('data.tenant_status', 'suspended');
    }
}
