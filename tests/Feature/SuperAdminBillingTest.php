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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);
        $this->superadmin = User::factory()->create(['is_super_admin' => true]);
    }

    private function makeTenant(string $id, User $owner): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => 'active']));
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);

        return $tenant;
    }

    public function test_per_shop_subscription_is_idempotent_isolated_and_renewal_is_sandboxed(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $a = $this->makeTenant('billing-a', $owner);
        $b = $this->makeTenant('billing-b', $owner);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);
        $basic = Plan::create(['name' => 'Basic', 'slug' => 'basic', 'price' => 50000, 'interval' => 'month']);

        $first = $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $pro->id,
            'idempotency_key' => 'key-a1',
        ])->assertOk();
        $firstId = $first->json('data.id');
        $this->assertSame('pro', $first->json('data.plan.slug'));

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $pro->id,
            'idempotency_key' => 'key-a1',
        ])->assertOk()->assertJsonPath('data.id', $firstId);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $a->id)->count());

        $second = $this->postJson("http://platform.localhost/api/superadmin/tenants/{$b->id}/subscription", [
            'plan_id' => $basic->id,
            'idempotency_key' => 'key-b1',
        ])->assertOk();
        $bSubId = $second->json('data.id');

        // Đổi gói A không ảnh hưởng B cùng chủ.
        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $basic->id,
            'idempotency_key' => 'key-a2',
        ])->assertOk()->assertJsonPath('data.plan.slug', 'basic');

        $this->assertSame('cancelled', Subscription::query()->find($firstId)->status);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $a->id)->where('status', 'active')->count());
        $stillB = Subscription::query()->find($bSubId);
        $this->assertSame('active', $stillB->status);
        $this->assertSame($basic->id, $stillB->plan_id);

        $activeA = Subscription::query()->where('tenant_id', $a->id)->where('status', 'active')->sole();
        $previousEnd = $activeA->ends_at->toIso8601String();

        $renewed = $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew", [
            'idempotency_key' => 'renew-a1',
        ])->assertOk();
        $renewed->assertJsonPath('data.invoice.status', 'paid');
        $renewed->assertJsonPath('data.transaction.gateway', 'sepay_sandbox');
        $renewed->assertJsonPath('data.transaction.environment', 'sandbox');
        $newEnd = $renewed->json('data.subscription.ends_at');
        $this->assertNotSame($previousEnd, $newEnd);
        $this->assertSame(1, PlatformInvoice::query()->where('subscription_id', $activeA->id)->count());
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $renewed->json('data.invoice.id'))->count());

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew", [
            'idempotency_key' => 'renew-a1',
        ])->assertOk()->assertJsonPath('data.subscription.ends_at', $newEnd);
        $this->assertSame(1, PlatformInvoice::query()->where('subscription_id', $activeA->id)->count());
        $this->assertSame(1, SaasTransaction::query()->count());

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/cancel", ['reason' => 'Test cancel'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew")
            ->assertStatus(422);

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$bSubId}/expire")
            ->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_coupons_invoices_sandbox_payments_refunds_reconciliation_and_gateway_events(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('billing-c', $owner);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);

        $this->postJson('http://platform.localhost/api/superadmin/coupons', [
            'code' => 'save10',
            'discount_type' => 'percent',
            'value' => 10,
            'max_redemptions' => 1,
        ])->assertCreated()->assertJsonPath('data.code', 'SAVE10');

        Coupon::create([
            'code' => 'OLD10',
            'discount_type' => 'fixed',
            'value' => 1000,
            'starts_at' => now()->subDays(10),
            'expires_at' => now()->subDay(),
            'is_active' => true,
        ]);

        $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'coupon_code' => 'OLD10',
        ])->assertStatus(422)->assertJsonValidationErrors('coupon_code');

        $discounted = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'coupon_code' => 'SAVE10',
        ])->assertCreated();
        $discounted->assertJsonPath('data.amount', '90000.00');
        $discounted->assertJsonPath('data.discount_amount', '10000.00');
        $discounted->assertJsonPath('data.status', 'pending');
        $this->assertSame(1, Coupon::query()->where('code', 'SAVE10')->value('redeemed_count'));

        $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'coupon_code' => 'SAVE10',
        ])->assertStatus(422)->assertJsonValidationErrors('coupon_code');

        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');

        $paid = $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'idempotency_key' => 'pay-1',
        ])->assertOk();
        $paid->assertJsonPath('data.invoice.status', 'paid');
        $paid->assertJsonPath('data.transaction.gateway', 'sepay_sandbox');
        $paid->assertJsonPath('data.transaction.environment', 'sandbox');
        $paid->assertJsonPath('data.already_paid', false);
        $transactionId = $paid->json('data.transaction.id');

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'idempotency_key' => 'pay-1',
        ])->assertOk()->assertJsonPath('data.transaction.id', $transactionId);
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay")
            ->assertOk()->assertJsonPath('data.already_paid', true);
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $invoice['id'])->count());

        $refund = $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/refund", [
            'amount' => 4000,
            'reason' => 'Hoàn một phần',
            'idempotency_key' => 'refund-1',
        ])->assertOk();
        $refund->assertJsonPath('data.invoice.refunded_amount', '4000.00');
        $refund->assertJsonPath('data.transaction.type', 'refund');
        $refundTxId = $refund->json('data.transaction.id');

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/refund", [
            'amount' => 4000,
            'idempotency_key' => 'refund-1',
        ])->assertOk()->assertJsonPath('data.transaction.id', $refundTxId);

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/refund", [
            'amount' => 97000,
        ])->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->getJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/reconcile")
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.totals.payments', '100000.00')
            ->assertJsonPath('data.totals.refunds', '4000.00')
            ->assertJsonPath('data.totals.net', '96000.00');

        // Gateway events: sai thứ tự, trùng lặp và ghi tiền/gia hạn hai lần đều bị chặn.
        $couponInvoice = PlatformInvoice::query()->where('coupon_code', 'SAVE10')->sole();

        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-out-of-order',
            'type' => 'invoice.refunded',
            'payload' => [
                'invoice_id' => $couponInvoice->id,
                'reference' => $couponInvoice->invoice_number,
                'amount' => 1000,
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'out_of_order_unpaid');
        $this->assertSame('pending', $couponInvoice->fresh()->status);

        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-paid',
            'type' => 'invoice.paid',
            'payload' => [
                'invoice_id' => $couponInvoice->id,
                'reference' => $couponInvoice->invoice_number,
                'amount' => '90000.00',
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame('paid', $couponInvoice->fresh()->status);
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $couponInvoice->id)->count());

        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-paid',
            'type' => 'invoice.paid',
            'payload' => [
                'invoice_id' => $couponInvoice->id,
                'reference' => $couponInvoice->invoice_number,
                'amount' => '90000.00',
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'duplicate');

        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-paid-2',
            'type' => 'invoice.paid',
            'payload' => [
                'invoice_id' => $couponInvoice->id,
                'reference' => $couponInvoice->invoice_number,
                'amount' => '90000.00',
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'duplicate_payment');
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $couponInvoice->id)->count());

        // Webhook công khai kiểm HMAC, chống trùng.
        $webhookInvoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');

        config(['services.sepay_saas.webhook_secret' => 'whsec-test']);
        $raw = json_encode([
            'event_id' => 'evt-webhook',
            'type' => 'invoice.paid',
            'data' => [
                'invoice_id' => $webhookInvoice['id'],
                'reference' => $webhookInvoice['invoice_number'],
                'amount' => $webhookInvoice['amount'],
                'environment' => 'sandbox',
            ],
        ]);
        $signature = hash_hmac('sha256', $raw, 'whsec-test');

        $this->call('POST', 'http://localhost/api/webhooks/sepay-saas', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEPAY_SIGNATURE' => $signature,
        ], $raw)->assertOk()->assertJsonPath('outcome', 'processed');
        $this->assertSame('paid', PlatformInvoice::query()->find($webhookInvoice['id'])->status);

        $this->call('POST', 'http://localhost/api/webhooks/sepay-saas', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEPAY_SIGNATURE' => 'invalid',
        ], $raw)->assertStatus(401);
    }

    public function test_incoming_payment_requires_amount_reference_expiry_state_and_sandbox_and_queues_mismatches(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('billing-verify', $owner);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-v', 'price' => 100000, 'interval' => 'month']);

        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');

        // Underpayment -> unpaid + reconciliation case.
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 99000,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);

        // Overpayment -> unpaid + reconciliation case.
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100001,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');

        // Wrong reference and wrong environment fail closed.
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => 'WRONG-REFERENCE',
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => $invoice['invoice_number'],
            'environment' => 'production',
        ])->assertStatus(422)->assertJsonValidationErrors('payment');

        $reconciliation = $this->getJson('http://platform.localhost/api/superadmin/billing/reconciliation?status=open')
            ->assertOk();
        $issues = collect($reconciliation->json('data'))->pluck('issue')->all();
        $this->assertContains('underpaid', $issues);
        $this->assertContains('overpaid', $issues);
        $this->assertContains('reference_mismatch', $issues);
        $this->assertContains('environment_invalid', $issues);

        // Expired invoice cannot be paid with a valid reference/amount either.
        $this->travel(8)->days();
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);

        // Gateway event underpayment stays unpaid and records reconciliation.
        $this->travelBack();
        $second = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');
        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-underpaid',
            'type' => 'invoice.paid',
            'payload' => [
                'invoice_id' => $second['id'],
                'reference' => $second['invoice_number'],
                'amount' => '99999',
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'underpaid');
        $this->assertSame('pending', PlatformInvoice::query()->find($second['id'])->status);
        $this->assertSame(
            'needs_reconciliation',
            $this->getJson("http://platform.localhost/api/superadmin/invoices/{$second['id']}/reconcile")->json('data.status')
        );
        $this->assertSame(0, SaasTransaction::query()->where('platform_invoice_id', $second['id'])->count());
    }

    public function test_payment_never_extends_cancelled_or_superseded_subscription(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('billing-plan-state', $owner);
        $planA = Plan::create(['name' => 'A', 'slug' => 'plan-a', 'price' => 100000, 'interval' => 'month']);
        $planB = Plan::create(['name' => 'B', 'slug' => 'plan-b', 'price' => 200000, 'interval' => 'month']);

        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'subscription_id' => $subscription->id,
        ])->assertCreated()->json('data');

        $endsBefore = $subscription->fresh()->ends_at->toIso8601String();
        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$subscription->id}/cancel", ['reason' => 'test'])
            ->assertOk();

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => $invoice['amount'],
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);
        $this->assertSame($endsBefore, $subscription->fresh()->ends_at->toIso8601String());
        $this->assertSame('cancelled', $subscription->fresh()->status);

        // Superseded plan: a newer active subscription exists for the same tenant.
        $oldSub = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $oldInvoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'subscription_id' => $oldSub->id,
        ])->assertCreated()->json('data');
        Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planB->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$oldInvoice['id']}/pay", [
            'amount' => $oldInvoice['amount'],
            'reference' => $oldInvoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($oldInvoice['id'])->status);
        $this->assertSame('active', $oldSub->fresh()->status);
    }

    public function test_sandbox_vietqr_instructions_fail_closed_and_merchant_invoice_creation_status(): void
    {
        config(['platform.billing.vietqr' => [
            'base_url' => 'https://img.vietqr.io/image',
            'template' => 'compact2',
            'bank_bin' => null,
            'bank_name' => null,
            'account_number' => null,
            'account_holder' => null,
        ]]);

        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('merchant-invoice-shop', $owner);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-m', 'price' => 100000, 'interval' => 'month']);
        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');

        // Chưa cấu hình ngân hàng sandbox -> fail closed, không trả QR giả.
        $this->getJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/payment-instructions")
            ->assertStatus(503)->assertJsonPath('code', 'payment_instructions_unconfigured');

        config(['platform.billing.vietqr' => [
            'base_url' => 'https://img.vietqr.io/image',
            'template' => 'compact2',
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'TENANTIFY SANDBOX',
        ]]);

        $instructions = $this->getJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/payment-instructions")
            ->assertOk()
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.reference', $invoice['invoice_number'])
            ->assertJsonPath('data.amount', '100000.00')
            ->assertJsonPath('data.bank.bank_bin', '970422')
            ->assertJsonPath('data.bank.account_number', '0123456789');
        $qr = $instructions->json('data.qr_url');
        $this->assertStringContainsString('970422-0123456789-compact2.png', $qr);
        $this->assertStringContainsString('amount=100000.00', $qr);
        $this->assertStringContainsString('addInfo='.$invoice['invoice_number'], $qr);

        // Merchant invoice creation/status/instructions, chỉ chủ shop.
        Sanctum::actingAs($owner);
        $created = $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated();
        $created->assertJsonPath('data.status', 'pending');
        $created->assertJsonPath('data.environment', 'sandbox');
        $this->assertNotNull($created->json('data.expires_at'));
        $merchantInvoiceId = $created->json('data.id');

        $this->getJson("http://localhost/api/subscription/invoices/{$merchantInvoiceId}")
            ->assertOk()
            ->assertJsonPath('data.payment_instructions_available', true)
            ->assertJsonPath('data.payment_instructions.environment', 'sandbox');
        $this->getJson("http://localhost/api/subscription/invoices/{$merchantInvoiceId}/payment-instructions")
            ->assertOk()
            ->assertJsonPath('data.reference', $created->json('data.invoice_number'));

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertForbidden();
        $this->getJson("http://localhost/api/subscription/invoices/{$merchantInvoiceId}")->assertForbidden();

        // Webhook chưa cấu hình secret hoặc sai môi trường -> 503 fail closed.
        config(['services.sepay_saas.webhook_secret' => null, 'services.sepay_saas.environment' => 'sandbox']);
        $raw = json_encode(['event_id' => 'x', 'type' => 'invoice.paid', 'data' => []]);
        $this->call('POST', 'http://localhost/api/webhooks/sepay-saas', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEPAY_SIGNATURE' => 'anything',
        ], $raw)->assertStatus(503)->assertJsonPath('code', 'webhook_not_configured');

        config(['services.sepay_saas.webhook_secret' => 'whsec', 'services.sepay_saas.environment' => 'production']);
        $this->call('POST', 'http://localhost/api/webhooks/sepay-saas', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEPAY_SIGNATURE' => hash_hmac('sha256', $raw, 'whsec'),
        ], $raw)->assertStatus(503)->assertJsonPath('code', 'billing_unconfigured');
    }
}
