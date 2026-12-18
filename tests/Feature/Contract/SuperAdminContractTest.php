<?php

namespace Tests\Feature\Contract;

use App\Models\App;
use App\Models\AppInstallation;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TestCase;

class SuperAdminContractTest extends TestCase
{
    use AssertsJsonShape, RefreshDatabase;

    private const BASE = '/api/superadmin';

    protected function setUp(): void
    {
        parent::setUp();

        // Giữ resolve host thật, tắt provisioning schema của tenant.
        config([
            'tenancy.bootstrappers' => [],
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($admin);
    }

    private function makeTenant(array $attributes = []): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create($attributes));
    }

    private function url(string $path): string
    {
        return 'http://platform.localhost'.self::BASE.'/'.$path;
    }

    public function test_tenants_index_is_paginated_and_keeps_the_tenant_shape(): void
    {
        $this->makeTenant(['id' => 'shopone', 'status' => 'active', 'created_at' => now()->subMinute()]);
        $this->makeTenant(['id' => 'poolclaimed', 'status' => 'active', 'created_at' => now()->subMinutes(2)]);
        $this->makeTenant(['id' => 'shopsusp', 'status' => 'suspended', 'created_at' => now()->subMinutes(3)]);
        // Fixture chưa được gán: không được xuất hiện trong danh sách/tổng số.
        $this->makeTenant(['id' => 'poolwait', 'status' => 'pool', 'created_at' => now()->subMinutes(4)]);
        $this->makeTenant(['id' => 'provwait', 'status' => 'provisioning', 'created_at' => now()->subMinutes(5)]);

        $response = $this->getJson($this->url('tenants'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        // Tenant trải phẳng các key trong cột `data` (vd theme_color), nên chỉ
        // khẳng định các key nền luôn tồn tại thay vì so exact toàn bộ.
        $first = $response->json('data.0');
        foreach (['id', 'created_at', 'updated_at', 'data', 'status', 'features_override', 'domains', 'users', 'active_subscription'] as $key) {
            $this->assertArrayHasKey($key, $first, "tenant thiếu key [{$key}]");
        }
        // Tổng số và danh sách chỉ tính tenant đã được gán.
        $response->assertJsonPath('meta.total', 3);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertSame(['shopone', 'poolclaimed', 'shopsusp'], $ids);
        $this->assertNotContains('poolwait', $ids);
        $this->assertNotContains('provwait', $ids);
    }

    public function test_tenant_show_puts_stats_in_meta(): void
    {
        $this->makeTenant(['id' => 'shoptwo', 'status' => 'active']);

        $response = $this->getJson($this->url('tenants/shoptwo'))->assertOk();

        $this->assertEnvelope($response, ['stats']);
        $response->assertJsonPath('meta.stats.products_count', 0);
        $response->assertJsonPath('meta.stats.orders_count', 0);
        $response->assertJsonPath('data.id', 'shoptwo');
    }

    public function test_tenant_resource_orders_current_root_subdomain_before_old_domain(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.central_domains' => ['tenantify.id.vn', 'platform.localhost', '127.0.0.1'],
        ]);

        $tenant = $this->makeTenant(['id' => 'shopdual', 'status' => 'active']);
        $tenant->domains()->create(['domain' => 'shopdual.localhost']);
        $tenant->domains()->create(['domain' => 'shopdual.tenantify.id.vn']);

        $this->getJson($this->url('tenants/shopdual'))
            ->assertOk()
            ->assertJsonCount(2, 'data.domains')
            ->assertJsonPath('data.domains.0.domain', 'shopdual.tenantify.id.vn')
            ->assertJsonPath('data.domains.1.domain', 'shopdual.localhost');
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

    public function test_plans_index_is_a_plain_data_list_with_counts(): void
    {
        Plan::create(['name' => 'Starter', 'slug' => 'starter', 'price' => 100, 'interval' => 'month']);

        $response = $this->getJson($this->url('plans'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, [
            'id', 'name', 'slug', 'price', 'interval', 'limits', 'features',
            'is_active', 'created_at', 'updated_at', 'subscriptions_count',
        ]);
        // decimal:2 giữ dạng chuỗi.
        $response->assertJsonPath('data.0.price', '100.00');
        $response->assertJsonPath('data.0.subscriptions_count', 0);
    }

    public function test_plan_show_returns_the_plan_in_data(): void
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 200, 'interval' => 'month']);

        $this->getJson($this->url('plans/'.$plan->id))
            ->assertOk()
            ->assertJsonPath('data.slug', 'pro')
            ->assertJsonPath('data.subscriptions_count', 0);
    }

    public function test_plan_store_and_update_keep_their_bodies(): void
    {
        $created = $this->postJson($this->url('plans'), [
            'name' => 'Business',
            'price' => 500,
            'interval' => 'year',
        ])->assertCreated();

        $created->assertJsonPath('message', 'SaaS Plan created successfully.');
        $created->assertJsonPath('data.slug', 'business');

        $this->putJson($this->url('plans/'.$created->json('data.id')), ['price' => 600])
            ->assertOk()
            ->assertJsonPath('message', 'SaaS Plan updated successfully.')
            ->assertJsonPath('data.price', '600.00');
    }

    public function test_plan_destroy_keeps_the_message_only_body(): void
    {
        $plan = Plan::create(['name' => 'Temp', 'slug' => 'temp', 'price' => 10, 'interval' => 'month']);

        $this->deleteJson($this->url('plans/'.$plan->id))
            ->assertOk()
            ->assertExactJson(['message' => 'SaaS Plan deleted successfully.']);
    }

    public function test_users_index_is_paginated_and_keeps_tenant_pivot(): void
    {
        $response = $this->getJson($this->url('users'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, [
            'id', 'name', 'email', 'email_verified_at', 'created_at',
            'updated_at', 'is_super_admin', 'is_platform_user', 'platform_role', 'tenants',
        ]);
        // Không bao giờ được lộ password / remember_token.
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
    }

    public function test_toggle_super_admin_returns_the_user_in_data(): void
    {
        $target = User::factory()->create(['is_super_admin' => false]);

        $this->putJson($this->url('users/'.$target->id.'/super-admin'), [
            'is_super_admin' => true,
        ])->assertOk()
            ->assertJsonPath('message', 'User super admin status updated successfully.')
            ->assertJsonPath('data.is_super_admin', true);
    }

    public function test_cannot_revoke_your_own_super_admin_and_keeps_422(): void
    {
        $me = auth()->user();

        $this->putJson($this->url('users/'.$me->id.'/super-admin'), [
            'is_super_admin' => false,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'You cannot revoke your own Super Admin privilege.');
    }

    public function test_dashboard_is_a_single_data_object_with_named_groups(): void
    {
        $base = now()->toImmutable();

        $shopone = $this->makeTenant(['id' => 'shopone', 'status' => 'active']);
        $poolclaimed = $this->makeTenant(['id' => 'poolclaimed', 'status' => 'active']);
        $shopsusp = $this->makeTenant(['id' => 'shopsusp', 'status' => 'suspended']);
        $this->makeTenant(['id' => 'poolwait', 'status' => 'pool']);
        $this->makeTenant(['id' => 'provwait', 'status' => 'provisioning']);
        // Tenant claim từ pool: created_at cũ nhưng domain gán gần đây,
        // nên danh sách phải xếp theo mốc gán domain thay vì created_at của tenant.
        $shopold = $this->makeTenant(['id' => 'shopold', 'status' => 'active']);

        foreach ([
            $shopone->getKey() => $base->subMinute(),
            $poolclaimed->getKey() => $base->subMinutes(2),
            $shopsusp->getKey() => $base->subMinutes(3),
            $shopold->getKey() => $base->subMinutes(10),
        ] as $id => $createdAt) {
            Tenant::query()->whereKey($id)->toBase()->update(['created_at' => $createdAt]);
        }

        Event::fakeFor(function () use ($shopold, $base) {
            $first = $shopold->domains()->create(['domain' => 'shopold-first.localhost']);
            $first->newQuery()->whereKey($first->getKey())->toBase()->update([
                'created_at' => $base->subSeconds(90),
                'updated_at' => $base->subSeconds(90),
            ]);
            // Domain thứ hai mới hơn: mốc dùng phải là domain sớm nhất (90s), không phải 10s.
            $latest = $shopold->domains()->create(['domain' => 'shopold-latest.localhost']);
            $latest->newQuery()->whereKey($latest->getKey())->toBase()->update([
                'created_at' => $base->subSeconds(10),
                'updated_at' => $base->subSeconds(10),
            ]);
        });

        $response = $this->getJson($this->url('dashboard'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, ['metrics', 'recent_tenants', 'plan_breakdown', 'plan_fees']);
        $response->assertJsonStructure([
            'data' => [
                'metrics' => [
                    'total_tenants', 'active_tenants', 'suspended_tenants',
                    'total_users', 'total_super_admins', 'total_plans', 'active_subscriptions',
                ],
            ],
        ]);

        // Chỉ tenant đã được gán mới vào tổng số và danh sách gần đây.
        $response->assertJsonPath('data.metrics.total_tenants', 4);
        $response->assertJsonPath('data.metrics.active_tenants', 3);
        $response->assertJsonPath('data.metrics.suspended_tenants', 1);

        // shopold lên trước poolclaimed nhờ domain sớm nhất (90s); tenant không có
        // domain vẫn hiện diện và giữ thứ tự theo created_at của tenant.
        $recentIds = collect($response->json('data.recent_tenants'))->pluck('id')->all();
        $this->assertSame(['shopone', 'shopold', 'poolclaimed', 'shopsusp'], $recentIds);
    }

    public function test_dashboard_plan_fees_returns_six_vietnam_months(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 17:00:00', 'UTC'), function (): void {
            $tenant = $this->makeTenant();
            $rows = [
                ['JUN-OUT', 'paid', '2026-06-30 16:59:59', 999.00],
                ['JUL', 'paid', '2026-06-30 17:00:00', 100.10],
                ['AUG', 'paid', '2026-07-31 17:00:00', 200.20],
                ['SEP-A', 'paid', '2026-09-15 03:00:00', 300.30],
                ['SEP-B', 'paid', '2026-09-20 03:00:00', -100.10],
                ['NOV-A', 'paid', '2026-11-30 16:59:59', 700.70],
                ['NOV-B', 'paid', '2026-11-10 00:00:00', -50.25],
                ['DEC-A', 'paid', '2026-12-01 00:00:00', 10.25],
                ['DEC-B', 'paid', '2026-12-04 05:00:00', 5.50],
                ['DEC-CUTOFF', 'paid', '2026-12-05 17:00:00', 4.25],
                ['DEC-FUTURE', 'paid', '2026-12-05 17:00:01', 999.00],
                ['PENDING', 'pending', '2026-10-10 00:00:00', 400.40],
                ['FAILED', 'failed', '2026-10-11 00:00:00', 500.50],
                ['NULL', 'paid', null, 600.60],
                ['DELETED', 'paid', '2026-10-12 00:00:00', 800.80],
            ];

            foreach ($rows as [$suffix, $status, $paidAt, $amount]) {
                $invoice = PlatformInvoice::create([
                    'tenant_id' => $tenant->id,
                    'invoice_number' => 'ADMIN012-'.$suffix,
                    'status' => $status,
                    'paid_at' => $paidAt,
                    'amount' => $amount,
                ]);

                if ($suffix === 'DELETED') {
                    $invoice->delete();
                }
            }

            $months = $this->getJson($this->url('dashboard'))->assertOk()->json('data.plan_fees.months');
            $this->assertSame(
                ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'],
                array_column($months, 'month')
            );

            $expected = [100.10, 200.20, 200.20, 0.0, 650.45, 20.0];
            foreach ($expected as $index => $amount) {
                $this->assertEqualsWithDelta($amount, $months[$index]['amount'], 0.0001);
            }
        });
    }

    public function test_apps_index_searches_paginates_and_never_exposes_client_secret(): void
    {
        $tenant = $this->makeTenant(['id' => 'appshop', 'status' => 'active']);
        $alpha = App::create([
            'name' => 'Alpha App',
            'client_id' => 'alpha-client',
            'client_secret' => 'super-secret-alpha',
            'scopes' => 'read orders',
            'redirect_uri' => 'https://alpha.example.test/callback',
            'is_active' => true,
        ]);
        App::create([
            'name' => 'Beta App',
            'client_id' => 'beta-client',
            'client_secret' => 'super-secret-beta',
            'scopes' => null,
            'redirect_uri' => 'https://beta.example.test/callback',
            'is_active' => false,
        ]);
        Event::fakeFor(fn () => AppInstallation::create([
            'tenant_id' => $tenant->id,
            'app_id' => $alpha->id,
            'access_token' => hash('sha256', 'token'),
        ]));

        $response = $this->getJson($this->url('apps?search=alpha&page=1'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('meta.current_page', 1);
        $this->assertJsonListKeys($response, [
            'id', 'name', 'client_id', 'scopes', 'redirect_uri', 'is_active', 'installations_count',
        ]);
        $response->assertJsonPath('data.0.client_id', 'alpha-client');
        $response->assertJsonPath('data.0.is_active', true);
        $response->assertJsonPath('data.0.installations_count', 1);
        $this->assertArrayNotHasKey('client_secret', $response->json('data.0'));
        $this->assertStringNotContainsString('super-secret-alpha', $response->getContent());

        $this->getJson($this->url('apps/'.$alpha->id))
            ->assertOk()
            ->assertJsonPath('data.installations_count', 1)
            ->assertJsonMissingPath('data.client_secret');
    }

    public function test_app_crud_omits_secret_preserves_it_when_omitted_and_blocks_delete_when_installed(): void
    {
        $created = $this->postJson($this->url('apps'), [
            'name' => 'Partner App',
            'client_id' => 'partner-client',
            'client_secret' => 'raw-partner-secret',
            'scopes' => 'read',
            'redirect_uri' => 'https://partner.example.test/callback',
            'is_active' => true,
        ])->assertCreated();

        $created->assertJsonPath('message', 'App created successfully.');
        $created->assertJsonPath('data.client_id', 'partner-client');
        $created->assertJsonPath('data.installations_count', 0);
        $this->assertArrayNotHasKey('client_secret', $created->json('data'));

        $appId = $created->json('data.id');
        $this->assertDatabaseHas('apps', ['id' => $appId, 'client_secret' => 'raw-partner-secret']);

        $updated = $this->putJson($this->url('apps/'.$appId), [
            'name' => 'Partner App Renamed',
            'client_id' => 'partner-client',
            'redirect_uri' => 'https://partner.example.test/callback',
            'is_active' => false,
        ])->assertOk();

        $updated->assertJsonPath('data.name', 'Partner App Renamed');
        $updated->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('apps', ['id' => $appId, 'client_secret' => 'raw-partner-secret']);

        $this->putJson($this->url('apps/'.$appId), ['client_secret' => 'rotated-partner-secret'])
            ->assertOk();
        $this->assertDatabaseHas('apps', ['id' => $appId, 'client_secret' => 'rotated-partner-secret']);

        $tenant = $this->makeTenant(['id' => 'installedshop', 'status' => 'active']);
        Event::fakeFor(fn () => AppInstallation::create([
            'tenant_id' => $tenant->id,
            'app_id' => $appId,
            'access_token' => hash('sha256', 'token'),
        ]));

        $this->deleteJson($this->url('apps/'.$appId))->assertStatus(409);
        $this->assertDatabaseHas('apps', ['id' => $appId]);

        $fresh = App::create([
            'name' => 'Fresh App',
            'client_id' => 'fresh-client',
            'client_secret' => 'fresh-secret',
            'scopes' => null,
            'redirect_uri' => 'https://fresh.example.test/callback',
            'is_active' => true,
        ]);

        $this->deleteJson($this->url('apps/'.$fresh->id))
            ->assertOk()
            ->assertJsonPath('message', 'App deleted successfully.');
        $this->assertDatabaseMissing('apps', ['id' => $fresh->id]);

        foreach (AuditLog::query()->whereIn('action', ['app.created', 'app.updated', 'app.deleted'])->get() as $log) {
            $this->assertStringNotContainsString('partner-secret', json_encode($log->changes));
            $this->assertStringNotContainsString('rotated-partner-secret', json_encode($log->changes));
        }
    }

    public function test_app_redirect_uri_requires_an_http_or_https_url(): void
    {
        $payload = [
            'name' => 'URL App',
            'client_id' => 'url-client',
            'client_secret' => 'url-secret',
            'scopes' => null,
            'redirect_uri' => 'javascript:alert(1)',
            'is_active' => true,
        ];

        $this->postJson($this->url('apps'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('redirect_uri');

        $this->postJson($this->url('apps'), ['redirect_uri' => 'ftp://example.test/cb'] + $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('redirect_uri');

        $app = App::create([
            'name' => 'URL App',
            'client_id' => 'url-client',
            'client_secret' => 'url-secret',
            'scopes' => null,
            'redirect_uri' => 'https://url.example.test/cb',
            'is_active' => true,
        ]);

        $this->putJson($this->url('apps/'.$app->id), ['redirect_uri' => 'not-a-url'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('redirect_uri');

        $this->putJson($this->url('apps/'.$app->id), ['redirect_uri' => 'http://url.example.test/cb'])
            ->assertOk()
            ->assertJsonPath('data.redirect_uri', 'http://url.example.test/cb');
    }

    public function test_user_create_and_update_omit_password_and_revoke_sessions_on_sensitive_change(): void
    {
        $created = $this->postJson($this->url('users'), [
            'name' => 'Platform Staff',
            'email' => 'staff@example.test',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
            'is_super_admin' => true,
            'platform_role' => 'super_admin',
        ])->assertCreated();

        $created->assertJsonPath('message', 'User created successfully.');
        $created->assertJsonPath('data.email', 'staff@example.test');
        $this->assertArrayNotHasKey('password', $created->json('data'));

        $newUser = User::where('email', 'staff@example.test')->firstOrFail();
        $this->assertFalse((bool) $newUser->is_super_admin);
        $this->assertNull($newUser->platform_role);
        $this->assertTrue(Hash::check('Secret123!', $newUser->password));

        $this->postJson($this->url('users'), [
            'name' => 'Missing Confirm',
            'email' => 'confirm@example.test',
            'password' => 'Secret123!',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $target = User::factory()->create(['name' => 'Old Name', 'email' => 'old@example.test']);
        $target->createToken('browser');

        $renamed = $this->putJson($this->url('users/'.$target->id), [
            'name' => 'Renamed',
            'is_super_admin' => true,
            'platform_role' => 'super_admin',
        ])->assertOk();

        $renamed->assertJsonPath('message', 'User updated successfully.');
        $renamed->assertJsonPath('data.name', 'Renamed');
        $this->assertSame(1, $target->tokens()->count());
        $this->assertFalse((bool) $target->fresh()->is_super_admin);
        $this->assertNull($target->fresh()->platform_role);

        $updated = $this->putJson($this->url('users/'.$target->id), [
            'email' => 'new@example.test',
        ])->assertOk();

        $this->assertArrayNotHasKey('password', $updated->json('data'));
        $target->refresh();
        $this->assertSame('new@example.test', $target->email);
        $this->assertNull($target->email_verified_at);
        $this->assertSame(0, $target->tokens()->count());

        $target->createToken('after-email-change');
        $passwordUpdated = $this->putJson($this->url('users/'.$target->id), [
            'password' => 'Another123!',
            'password_confirmation' => 'Another123!',
        ])->assertOk();

        $this->assertArrayNotHasKey('password', $passwordUpdated->json('data'));
        $target->refresh();
        $this->assertTrue(Hash::check('Another123!', $target->password));
        $this->assertSame(0, $target->tokens()->count());

        $log = AuditLog::query()->where('action', 'user.updated')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('Another123!', json_encode($log->changes));

        // Extras cannot demote the last super admin or change platform fields.
        $admin = auth()->user();
        $this->putJson($this->url('users/'.$admin->id), [
            'name' => 'Still Admin',
            'is_super_admin' => false,
            'platform_role' => null,
        ])->assertOk();
        $admin->refresh();
        $this->assertTrue((bool) $admin->is_super_admin);
    }

    public function test_platform_invoice_pdf_returns_a_binary_pdf(): void
    {
        $tenant = $this->makeTenant(['id' => 'pdfshop', 'status' => 'active']);
        $plan = Plan::create(['name' => 'Starter', 'slug' => 'pdf-starter', 'price' => 100, 'interval' => 'month']);
        $invoice = PlatformInvoice::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'invoice_number' => 'PDF-001',
            'amount' => 100,
            'status' => 'paid',
            'paid_at' => now(),
            'notes' => 'Hóa đơn mô phỏng tiếng Việt',
        ]);

        $invoice->load(['tenant.domains', 'plan']);
        $html = view('pdf.platform-invoice', ['invoice' => $invoice])->render();
        $this->assertStringContainsString('VND 100.00', $html);
        $this->assertStringContainsString('DejaVu Sans', $html);
        $this->assertStringContainsString('HÓA ĐƠN MÔ PHỎNG', $html);
        $this->assertStringContainsString('SANDBOX', $html);
        $this->assertStringNotContainsString('$100', $html);

        $invoice->currency = 'USD';
        $usdHtml = view('pdf.platform-invoice', ['invoice' => $invoice])->render();
        $this->assertStringContainsString('USD 100.00', $usdHtml);
        $this->assertStringNotContainsString('$100', $usdHtml);

        $response = $this->get($this->url('invoices/'.$invoice->id.'/pdf'))->assertOk();

        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('DejaVuSans', $response->getContent());
    }
}
