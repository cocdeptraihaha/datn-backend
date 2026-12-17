<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MerchantInvoicePlanFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
            'services.sepay_saas.environment' => 'sandbox',
            'services.sepay_saas.webhook_secret' => 'whsec-merchant',
            'platform.billing.invoice_expiry_days' => 7,
            'subscription.default_plan_slug' => 'starter',
        ]);
    }

    private function makeTenant(string $id, string $status = 'active'): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => $status, 'store_name' => 'Shop '.$id]));
    }

    private function addOwner(Tenant $tenant, ?User $owner = null): User
    {
        $owner ??= User::factory()->create();
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);

        return $owner;
    }

    private function plan(string $slug, float $price, string $interval = 'month', bool $active = true): Plan
    {
        return Plan::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'price' => $price,
            'interval' => $interval,
            'is_active' => $active,
        ]);
    }

    private function payViaWebhook(mixed $invoice, ?float $amount = null, ?string $reference = null, ?string $eventId = null): string
    {
        if ($invoice instanceof PlatformInvoice) {
            $model = $invoice;
        } elseif ($invoice instanceof TestResponse) {
            $model = PlatformInvoice::query()->findOrFail($invoice->json('data.id'));
        } else {
            $model = PlatformInvoice::query()->findOrFail($invoice['id']);
        }
        $eventId ??= 'evt-'.Str::lower(Str::random(12));

        $raw = json_encode([
            'event_id' => $eventId,
            'type' => 'invoice.paid',
            'data' => [
                'invoice_id' => $model->id,
                'reference' => $reference ?? $model->invoice_number,
                'amount' => $amount ?? (string) $model->amount,
                'environment' => 'sandbox',
            ],
        ]);
        $signature = hash_hmac('sha256', $raw, 'whsec-merchant');

        $response = $this->call('POST', 'http://localhost/api/webhooks/sepay-saas', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEPAY_SIGNATURE' => $signature,
        ], $raw)->assertOk();

        return (string) $response->json('outcome');
    }

    public function test_merchant_invoice_rejects_client_amount_expiry_and_inactive_plan_and_validates_coupons(): void
    {
        $tenant = $this->makeTenant('inv-tenant-a');
        $owner = $this->addOwner($tenant);
        $planA = $this->plan('plan-a', 200000);
        $planB = $this->plan('plan-b', 100000);
        $planYear = $this->plan('plan-year', 500000, 'year');
        $inactive = $this->plan('inactive', 90000, 'month', false);

        Sanctum::actingAs($owner);
        $url = 'http://localhost/api/subscription/invoices';

        // Client không được gửi giá/hạn thanh toán.
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id, 'amount' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id, 'expires_at' => now()->addMonth()->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');

        // Gói phải active/required.
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $inactive->id])
            ->assertStatus(422)->assertJsonValidationErrors('plan_id');
        $this->postJson($url, ['tenant_id' => $tenant->id])
            ->assertStatus(422)->assertJsonValidationErrors('plan_id');

        $today = now()->toDateString();
        $monthEnd = now()->addMonthNoOverflow()->toDateString();
        $yearEnd = now()->addYearNoOverflow()->toDateString();

        $created = $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'idempotency_key' => 'merchant-inv-1',
        ])->assertCreated();
        $created->assertJsonPath('data.amount', '200000.00')
            ->assertJsonPath('data.subtotal', '200000.00')
            ->assertJsonPath('data.kind', 'plan_change')
            ->assertJsonPath('data.billing_start', $today)
            ->assertJsonPath('data.billing_end', $monthEnd);
        $this->assertNotNull($created->json('data.expires_at'));
        $invoiceId = $created->json('data.id');

        // Idempotency key trả cùng hoá đơn, không tạo trùng.
        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'idempotency_key' => 'merchant-inv-1',
        ])->assertOk()->assertJsonPath('data.id', $invoiceId);
        $this->assertSame(1, PlatformInvoice::query()->count());
        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planB->id,
            'idempotency_key' => 'merchant-inv-1',
        ])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        // Tenant binding: người khác không tạo hoá đơn cho shop này.
        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id])
            ->assertForbidden();

        // Chu kỳ năm server-side.
        Sanctum::actingAs($owner);
        $yearly = $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planYear->id])
            ->assertCreated();
        $yearly->assertJsonPath('data.amount', '500000.00')
            ->assertJsonPath('data.billing_end', $yearEnd);

        // Coupon plan/cycle/per-tenant usage.
        $couponPlanA = Coupon::create([
            'code' => 'PLANA10',
            'discount_type' => 'percent',
            'value' => 10,
            'plan_id' => $planA->id,
            'billing_interval' => 'month',
            'max_redemptions_per_tenant' => 1,
            'is_active' => true,
        ]);
        Coupon::create([
            'code' => 'MONTHONLY',
            'discount_type' => 'fixed',
            'value' => 5000,
            'billing_interval' => 'month',
            'is_active' => true,
        ]);

        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planB->id, 'coupon_code' => $couponPlanA->code])
            ->assertStatus(422)->assertJsonValidationErrors('coupon_code');
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planYear->id, 'coupon_code' => 'MONTHONLY'])
            ->assertStatus(422)->assertJsonValidationErrors('coupon_code');

        $discounted = $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'coupon_code' => $couponPlanA->code,
            'idempotency_key' => 'coupon-use-1',
        ])->assertCreated()->assertJsonPath('data.amount', '180000.00');

        // Vượt lượt/tenant của coupon.
        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'coupon_code' => $couponPlanA->code,
            'idempotency_key' => 'coupon-use-2',
        ])->assertStatus(422)->assertJsonValidationErrors('coupon_code');

        // Tenant khác cùng coupon vẫn áp dụng được (per-tenant limit).
        $otherTenant = $this->makeTenant('inv-tenant-b');
        $otherOwner = $this->addOwner($otherTenant);
        Sanctum::actingAs($otherOwner);
        $this->postJson($url, [
            'tenant_id' => $otherTenant->id,
            'plan_id' => $planA->id,
            'coupon_code' => $couponPlanA->code,
        ])->assertCreated()->assertJsonPath('data.amount', '180000.00');

        // Coupon admin lưu được ràng buộc plan/cycle/per-tenant.
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->postJson('http://platform.localhost/api/superadmin/coupons', [
            'code' => 'ADMINPLAN',
            'discount_type' => 'fixed',
            'value' => 10000,
            'plan_id' => $planB->id,
            'billing_interval' => 'month',
            'max_redemptions_per_tenant' => 2,
        ])->assertCreated()
            ->assertJsonPath('data.plan_id', $planB->id)
            ->assertJsonPath('data.billing_interval', 'month')
            ->assertJsonPath('data.max_redemptions_per_tenant', 2);

        // Payment amount forged/under -> vẫn pending.
        $discountedId = $discounted->json('data.id');
        $this->assertSame('underpaid', $this->payViaWebhook($discounted, 179999));
        $this->assertSame('pending', PlatformInvoice::query()->find($discountedId)->status);
        $this->assertSame('processed', $this->payViaWebhook($discounted, 180000));
        $this->assertSame('paid', PlatformInvoice::query()->find($discountedId)->status);
    }

    public function test_merchant_renewal_invoice_extends_once_and_blocks_superseded_renewal(): void
    {
        $tenant = $this->makeTenant('renew-tenant');
        $owner = $this->addOwner($tenant);
        $planA = $this->plan('renew-a', 120000);
        $planB = $this->plan('renew-b', 180000);

        $endsAt = now()->addDays(12)->startOfSecond();
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now()->subDays(18),
            'ends_at' => $endsAt->copy(),
        ]);

        Sanctum::actingAs($owner);
        $invoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'idempotency_key' => 'renew-1',
        ])->assertCreated()
            ->assertJsonPath('data.kind', 'renewal')
            ->assertJsonPath('data.subscription_id', $subscription->id)
            ->assertJsonPath('data.source_subscription_id', $subscription->id)
            ->assertJsonPath('data.amount', '120000.00')
            ->assertJsonPath('data.billing_start', $endsAt->toDateString())
            ->assertJsonPath('data.billing_end', $endsAt->copy()->addMonthNoOverflow()->toDateString());

        $invoiceModel = PlatformInvoice::query()->findOrFail($invoice->json('data.id'));

        $this->assertSame('processed', $this->payViaWebhook($invoiceModel));
        $subscription->refresh();
        $expectedEnd = $endsAt->copy()->addMonthNoOverflow();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->ends_at->equalTo($expectedEnd));
        $this->assertNotNull($invoiceModel->fresh()->renewed_at);

        // Gửi lặp cùng hoặc khác event không gia hạn lần nữa.
        $this->assertSame('duplicate_payment', $this->payViaWebhook($invoiceModel));
        $this->assertSame('duplicate_payment', $this->payViaWebhook($invoiceModel, null, null, 'evt-second-renew'));
        $this->assertTrue($subscription->fresh()->ends_at->equalTo($expectedEnd));
        $this->assertSame(1, SaasTransaction::query()->where('type', 'payment')->count());

        // Renewal stale: superadmin đổi shop sang gói khác trước khi thanh toán invoice gia hạn cũ.
        $staleInvoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'idempotency_key' => 'renew-2',
        ])->assertCreated();
        $staleModel = PlatformInvoice::query()->findOrFail($staleInvoice->json('data.id'));

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/subscription", [
            'plan_id' => $planB->id,
            'idempotency_key' => 'change-b-before-renew',
        ])->assertOk();
        $this->assertSame('cancelled', $subscription->fresh()->status);

        $outcome = $this->payViaWebhook($staleModel);
        $this->assertContains($outcome, ['subscription_cancelled', 'plan_superseded']);
        $this->assertSame('pending', $staleModel->fresh()->status);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->count());
    }

    public function test_merchant_plan_change_assigns_purchased_plan_once_and_blocks_stale_or_duplicate(): void
    {
        $tenant = $this->makeTenant('change-tenant');
        $owner = $this->addOwner($tenant);
        $planA = $this->plan('change-a', 100000);
        $planB = $this->plan('change-b', 200000);
        $planC = $this->plan('change-c', 300000);

        $old = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
        ]);

        Sanctum::actingAs($owner);
        $invoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planB->id,
            'idempotency_key' => 'change-to-b',
        ])->assertCreated()
            ->assertJsonPath('data.kind', 'plan_change')
            ->assertJsonPath('data.subscription_id', null)
            ->assertJsonPath('data.source_subscription_id', $old->id)
            ->assertJsonPath('data.amount', '200000.00');
        $model = PlatformInvoice::query()->findOrFail($invoice->json('data.id'));

        $this->assertSame('processed', $this->payViaWebhook($model));

        $old->refresh();
        $this->assertSame('cancelled', $old->status);
        $active = Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->sole();
        $this->assertSame($planB->id, $active->plan_id);
        $this->assertSame($owner->id, $active->user_id);
        $this->assertSame($model->billing_start->toDateString(), $active->starts_at->toDateString());
        $this->assertSame($model->billing_end->toDateString(), $active->ends_at->toDateString());
        $paid = $model->fresh();
        $this->assertSame('paid', $paid->status);
        $this->assertSame($active->id, $paid->subscription_id);
        $this->assertNotNull($paid->renewed_at);
        $this->assertSame(2, Subscription::query()->where('tenant_id', $tenant->id)->count());

        // Duplicate event không tạo gói thứ ba, không đổi gói.
        $this->assertSame('duplicate_payment', $this->payViaWebhook($paid));
        $this->assertSame('duplicate_payment', $this->payViaWebhook($paid, null, null, 'evt-change-b-2'));
        $this->assertSame(2, Subscription::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->count());

        // Shop chưa có gói: plan_change tạo đúng 1 subscription active.
        $freshTenant = $this->makeTenant('fresh-tenant');
        $freshOwner = $this->addOwner($freshTenant);
        Sanctum::actingAs($freshOwner);
        $freshInvoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $freshTenant->id,
            'plan_id' => $planA->id,
            'idempotency_key' => 'fresh-plan-a',
        ])->assertCreated()->assertJsonPath('data.source_subscription_id', null);
        $freshModel = PlatformInvoice::query()->findOrFail($freshInvoice->json('data.id'));
        $this->assertSame('processed', $this->payViaWebhook($freshModel));
        $this->assertSame(1, Subscription::query()->where('tenant_id', $freshTenant->id)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $freshTenant->id)->where('status', 'active')->where('plan_id', $planA->id)->count());

        // Stale plan change: shop đã bị đổi sang Plan C trước khi invoice Plan B được trả.
        $staleTenant = $this->makeTenant('stale-tenant');
        $staleOwner = $this->addOwner($staleTenant);
        $staleOld = Subscription::create([
            'tenant_id' => $staleTenant->id,
            'user_id' => $staleOwner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($staleOwner);
        $staleInvoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $staleTenant->id,
            'plan_id' => $planB->id,
            'idempotency_key' => 'stale-to-b',
        ])->assertCreated();
        $staleModel = PlatformInvoice::query()->findOrFail($staleInvoice->json('data.id'));

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$staleTenant->id}/subscription", [
            'plan_id' => $planC->id,
            'idempotency_key' => 'c-before-b',
        ])->assertOk();

        $outcome = $this->payViaWebhook($staleModel);
        $this->assertSame('plan_superseded', $outcome);
        $this->assertSame('pending', $staleModel->fresh()->status);
        $this->assertSame($planC->id, Subscription::query()->where('tenant_id', $staleTenant->id)->where('status', 'active')->sole()->plan_id);
        $this->assertSame(0, Subscription::query()->where('tenant_id', $staleTenant->id)->where('plan_id', $planB->id)->count());
        $this->assertSame(0, SaasTransaction::query()->where('platform_invoice_id', $staleModel->id)->count());

        // Tenant binding khi thanh toán: tenant không còn được gán (pool) bị từ chối.
        $poolTenant = $this->makeTenant('pool-invoice-tenant', 'pool');
        $poolInvoice = PlatformInvoice::create([
            'tenant_id' => $poolTenant->id,
            'plan_id' => $planA->id,
            'kind' => 'plan_change',
            'invoice_number' => 'INV-POOL-1',
            'amount' => 100000,
            'status' => 'pending',
            'environment' => 'sandbox',
            'expires_at' => now()->addDay(),
        ]);
        $this->assertSame('tenant_invalid', $this->payViaWebhook($poolInvoice));
        $this->assertSame('pending', $poolInvoice->fresh()->status);
    }
}
