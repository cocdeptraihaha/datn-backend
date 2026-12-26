<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\Order;
use App\Models\TenantStatusHistory;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\DomainService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    public function test_suspended_tenant_blocks_writes_keeps_reads_support_ticket_and_restores_without_data_loss(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'shopsuspend', 'status' => 'active', 'store_name' => 'Shop S']));
        $tenant->domains()->create(['domain' => 'shopsuspend.localhost']);
        $owner = User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        $this->giveActiveSubscription($owner)->update(['tenant_id' => $tenant->id]);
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

    public function test_storefront_fails_closed_if_cached_tenant_has_no_central_record(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'stale-shop', 'status' => 'active']));
        $tenant->domains()->create(['domain' => 'stale-shop.localhost']);
        $this->giveActiveSubscription(User::factory()->create())->update(['tenant_id' => $tenant->id]);

        $this->getJson($this->tenantUrl('stale-shop.localhost', 'storefront-status'))
            ->assertOk()->assertJsonPath('data.open_for_sales', true);

        // Simulate an in-flight/stale resolver entry after the central record disappears.
        // Only the isolated test database is touched; bypass model events to preserve the stale cache.
        DB::table('tenants')->where('id', $tenant->id)->delete();
        $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);

        $this->getJson($this->tenantUrl('stale-shop.localhost', 'storefront-status'))->assertNotFound();
        $this->getJson($this->tenantUrl('stale-shop.localhost', 'shop-info'))->assertNotFound();
        $this->postJson($this->tenantUrl('stale-shop.localhost', 'checkout/quote'), [])->assertNotFound();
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
            'qr_status' => 'ready',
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
        $this->giveActiveSubscription($owner)->update(['tenant_id' => $tenant->id]);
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
