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

    public function test_merchant_purchase_change_and_renewal_share_default_expiry_and_can_retry_after_timeout(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->assertSame(15, config('platform.billing.invoice_expiry_minutes'));
        $tenant = $this->makeTenant('invoice-expiry-shop');
        $owner = $this->addOwner($tenant);
        $plan = $this->plan('expiry-plan', 100000);
        $otherPlan = $this->plan('expiry-plan-2', 200000);
        $otherTenant = $this->makeTenant('invoice-expiry-other');
        $otherOwner = $this->addOwner($otherTenant);
        $url = 'http://localhost/api/subscription/invoices';
        $payload = ['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'idempotency_key' => 'expiry-first'];

        Sanctum::actingAs($owner);
        $first = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.kind', 'plan_change')
            ->assertJsonPath('data.expires_at', now()->addMinutes(15)->toIso8601String())
            ->json('data');

        $this->travel(899)->seconds();
        $this->getJson($url.'/'.$first['id'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->travel(1)->seconds();
        $this->getJson($url.'/'.$first['id'])->assertOk()->assertJsonPath('data.status', 'expired');
        $this->assertSame('expired', $this->payViaWebhook($first));
        $this->assertSame('pending', PlatformInvoice::findOrFail($first['id'])->status);
        $this->assertSame(0, SaasTransaction::query()->where('platform_invoice_id', $first['id'])->count());
        $this->assertSame(0, Subscription::query()->where('tenant_id', $tenant->id)->count());

        // The same submission remains idempotent, even after expiration.
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.id', $first['id'])
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.expires_at', $first['expires_at']);
        // A deliberate new attempt has a new reference and independent payment window.
        $payload['idempotency_key'] = 'expiry-second';
        $second = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.expires_at', now()->addMinutes(15)->toIso8601String())->json('data');
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertNotSame($first['invoice_number'], $second['invoice_number']);
        $this->assertSame($first['expires_at'], PlatformInvoice::findOrFail($first['id'])->expires_at->toIso8601String());

        // Scoped plan filtering must not expose invoices from other tenants or plans.
        Sanctum::actingAs($otherOwner);
        $this->postJson($url, ['tenant_id' => $otherTenant->id, 'plan_id' => $plan->id])->assertCreated();
        Sanctum::actingAs($owner);
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $otherPlan->id])->assertCreated();
        $this->getJson($url.'?tenant_id='.$tenant->id.'&plan_id='.$plan->id.'&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $second['id']);
        $this->getJson($url.'?plan_id='.$plan->id.'&status=expired')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $first['id']);

        $this->assertSame('processed', $this->payViaWebhook($second));
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'renewal_subscription_id' => $subscription->id,
            'idempotency_key' => 'expiry-renewal',
        ])->assertCreated()->assertJsonPath('data.kind', 'renewal')
            ->assertJsonPath('data.expires_at', now()->addMinutes(15)->toIso8601String());
        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $otherPlan->id,
            'idempotency_key' => 'expiry-switch',
        ])->assertCreated()->assertJsonPath('data.kind', 'plan_change')
            ->assertJsonPath('data.expires_at', now()->addMinutes(15)->toIso8601String());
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

        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id, 'amount' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id, 'expires_at' => now()->addMonth()->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');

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

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planA->id])
            ->assertForbidden();

        Sanctum::actingAs($owner);
        $yearly = $this->postJson($url, ['tenant_id' => $tenant->id, 'plan_id' => $planYear->id])
            ->assertCreated();
        $yearly->assertJsonPath('data.amount', '500000.00')
            ->assertJsonPath('data.billing_end', $yearEnd);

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

        $this->postJson($url, [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'coupon_code' => $couponPlanA->code,
            'idempotency_key' => 'coupon-use-2',
        ])->assertStatus(422)->assertJsonValidationErrors('coupon_code');

        $otherTenant = $this->makeTenant('inv-tenant-b');
        $otherOwner = $this->addOwner($otherTenant);
        Sanctum::actingAs($otherOwner);
        $this->postJson($url, [
            'tenant_id' => $otherTenant->id,
            'plan_id' => $planA->id,
            'coupon_code' => $couponPlanA->code,
        ])->assertCreated()->assertJsonPath('data.amount', '180000.00');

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

        $discountedId = $discounted->json('data.id');
        $this->assertSame('underpaid', $this->payViaWebhook($discounted, 179999));
        $this->assertSame('pending', PlatformInvoice::query()->find($discountedId)->status);
        $this->assertSame('processed', $this->payViaWebhook($discounted, 180000));
        $this->assertSame('paid', PlatformInvoice::query()->find($discountedId)->status);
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

        $this->assertSame('duplicate_payment', $this->payViaWebhook($paid));
        $this->assertSame('duplicate_payment', $this->payViaWebhook($paid, null, null, 'evt-change-b-2'));
        $this->assertSame(2, Subscription::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->count());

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

    public function test_trial_same_plan_renewal_before_expiry_activates_once_and_survives_trial_end(): void
    {
        $tenant = $this->makeTenant('trial-renew-tenant');
        $owner = $this->addOwner($tenant);
        $plan = $this->plan('trial-renew', 100000);
        $trialEndsAt = now()->addDays(7)->startOfSecond();
        $trial = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
            'starts_at' => now(),
            'ends_at' => $trialEndsAt->copy(),
            'trial_ends_at' => $trialEndsAt->copy(),
        ]);

        Sanctum::actingAs($owner);
        $invoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'idempotency_key' => 'trial-renew-1',
        ])->assertCreated()
            ->assertJsonPath('data.kind', 'renewal')
            ->assertJsonPath('data.subscription_id', $trial->id)
            ->assertJsonPath('data.source_subscription_id', $trial->id)
            ->assertJsonPath('data.billing_start', $trialEndsAt->toDateString())
            ->assertJsonPath('data.billing_end', $trialEndsAt->copy()->addMonthNoOverflow()->toDateString());

        $invoiceModel = PlatformInvoice::query()->findOrFail($invoice->json('data.id'));
        $expectedEnd = $trialEndsAt->copy()->addMonthNoOverflow();

        $this->assertSame('processed', $this->payViaWebhook($invoiceModel));

        $trial->refresh();
        $this->assertSame('active', $trial->status);
        $this->assertTrue($trial->ends_at->equalTo($expectedEnd));

        $this->assertSame('duplicate_payment', $this->payViaWebhook($invoiceModel));
        $this->assertSame('duplicate_payment', $this->payViaWebhook($invoiceModel, null, null, 'evt-trial-renew-second'));
        $this->assertTrue($trial->fresh()->ends_at->equalTo($expectedEnd));
        $this->assertSame(1, SaasTransaction::query()->where('type', 'payment')->count());

        $this->travel(8)->days();
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->artisan('subscriptions:process')->assertSuccessful();

        $trial->refresh();
        $this->assertSame('active', $trial->status);
        $this->assertTrue($trial->ends_at->equalTo($expectedEnd));
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_expired_assigned_trial_stays_expired_until_paid_invoice_activates_plan(): void
    {
        $tenant = $this->makeTenant('trial-expired-tenant');
        $owner = $this->addOwner($tenant);
        $plan = $this->plan('trial-expired', 100000);
        $trialEndsAt = now()->addDays(7)->startOfSecond();
        $trial = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
            'starts_at' => now(),
            'ends_at' => $trialEndsAt->copy(),
            'trial_ends_at' => $trialEndsAt->copy(),
        ]);

        Sanctum::actingAs($owner);
        $this->travel(8)->days();

        $invoice = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'idempotency_key' => 'expired-trial-buy-1',
        ])->assertCreated()
            ->assertJsonPath('data.kind', 'plan_change')
            ->assertJsonPath('data.subscription_id', null)
            ->assertJsonPath('data.source_subscription_id', $trial->id);

        $this->assertSame('expired', $trial->fresh()->status);
        $this->assertSame(0, PlatformInvoice::query()->where('status', 'paid')->count());
        $this->assertSame(0, SaasTransaction::query()->count());

        $invoiceModel = PlatformInvoice::query()->findOrFail($invoice->json('data.id'));
        $this->assertSame('processed', $this->payViaWebhook($invoiceModel));

        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.can_create_store', true);
        $this->assertSame('expired', $trial->fresh()->status);
        $active = Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->sole();
        $this->assertSame($plan->id, $active->plan_id);
        $this->assertSame($owner->id, $active->user_id);
        $this->assertSame($invoiceModel->fresh()->subscription_id, $active->id);
    }
}
