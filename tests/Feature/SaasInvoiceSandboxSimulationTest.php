<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasGatewayEvent;
use App\Models\SaasPaymentReconciliation;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\SaasBankHubService;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaasInvoiceSandboxSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_XID = '11111111-1111-4111-8111-111111111111';

    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
            'subscription.default_plan_slug' => 'starter',
            'services.sepay_bank_hub' => [
                'enabled' => false,
                'simulation_enabled' => false,
                'client_id' => 'sandbox-id',
                'client_secret' => 'sandbox-secret',
                'ipn_key' => 'saas-ipn-key',
            ],
            'services.sepay_saas' => [
                'environment' => 'sandbox',
                'webhook_secret' => 'whsec-saas',
                'simulation_enabled' => true,
                'gateway' => 'sepay_sandbox',
            ],
            'platform.billing.bank_account_xid' => self::PLATFORM_XID,
            'platform.billing.vietqr' => [
                'base_url' => 'https://img.vietqr.io/image',
                'template' => 'compact2',
                'bank_bin' => '970422',
                'bank_name' => 'MBBank',
                'account_number' => '0123456789',
                'account_holder' => 'TENANTIFY SANDBOX',
            ],
        ]);
    }

    public function test_detail_flags_and_simulation_guard_by_owner_flag_state_and_expiry(): void
    {
        $tenant = $this->makeTenant('saas-guard');
        $owner = $this->addMember($tenant, 'owner');
        $admin = $this->addMember($tenant, 'admin');
        $outsider = User::factory()->create();
        $plan = $this->plan();
        $invoice = $this->invoice($tenant, $plan, ['expires_at' => now()->addDay()]);

        Sanctum::actingAs($owner);
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.can_simulate', true)
            ->assertJsonPath('data.can_download_pdf', false);

        Sanctum::actingAs($admin);
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.can_simulate', false);
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")->assertForbidden();

        Sanctum::actingAs($outsider);
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")->assertForbidden();
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")->assertForbidden();

        Sanctum::actingAs($owner);
        config(['services.sepay_saas.simulation_enabled' => false]);
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")
            ->assertOk()->assertJsonPath('data.can_simulate', false);
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")->assertNotFound();

        config(['services.sepay_saas.simulation_enabled' => true]);
        $qr = config('platform.billing.vietqr');
        config(['platform.billing.vietqr.account_holder' => null]);
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")
            ->assertOk()->assertJsonPath('data.can_simulate', false);
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")->assertNotFound();
        config(['platform.billing.vietqr' => $qr]);
        $expired = $this->invoice($tenant, $plan, ['invoice_number' => 'INV-202612-EXPIR1', 'expires_at' => now()->subMinute()]);
        $this->getJson("http://localhost/api/subscription/invoices/{$expired->id}")
            ->assertOk()->assertJsonPath('data.can_simulate', false);
        $this->postJson("http://localhost/api/subscription/invoices/{$expired->id}/simulate")
            ->assertStatus(422)->assertJsonValidationErrors('invoice');

        $paid = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-PAID01',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        $this->getJson("http://localhost/api/subscription/invoices/{$paid->id}")
            ->assertOk()
            ->assertJsonPath('data.can_simulate', false)
            ->assertJsonPath('data.can_download_pdf', true);
        $this->postJson("http://localhost/api/subscription/invoices/{$paid->id}/simulate")
            ->assertStatus(422)->assertJsonValidationErrors('invoice');
    }

    public function test_owner_simulation_posts_server_derived_payload_once_and_never_marks_paid(): void
    {
        $tenant = $this->makeTenant('saas-sim');
        $owner = $this->addMember($tenant, 'owner');
        $plan = $this->plan();
        $invoice = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-SIM123',
            'amount' => 250000,
            'subtotal' => 250000,
            'expires_at' => now()->addDay(),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response([
                'code' => 200,
                'data' => ['id' => 'SAAS-SIM-REF-1'],
            ], 201),
        ]);

        Sanctum::actingAs($owner);
        $first = $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.simulation_state', 'accepted')
            ->assertJsonPath('data.simulation_reference', 'SAAS-SIM-REF-1')
            ->assertJsonPath('data.can_simulate', false);

        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/transaction/create'
            && $request['bank_account_xid'] === self::PLATFORM_XID
            && $request['transfer_type'] === 'credit'
            && (int) $request['amount'] === 250000
            && $request['transaction_content'] === 'INV-202612-SIM123');

        $this->travel(31)->seconds();
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.simulation_reference', 'SAAS-SIM-REF-1');
        $this->assertCount(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/transaction/create'));
        $this->assertSame('pending', $invoice->fresh()->status);

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', [
            'transfer_type' => 'credit',
            'transaction_id' => 'saas-ipn-sim-1',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => '0123456789',
            'amount' => 250000,
            'currency' => 'VND',
            'content' => 'Thanh toan INV-202612-SIM123',
        ], ['Authorization' => 'Apikey saas-ipn-key'])->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $invoice->id)->count());
        $this->postJson("http://localhost/api/subscription/invoices/{$invoice->id}/simulate")
            ->assertStatus(422)->assertJsonValidationErrors('invoice');
        $this->getJson("http://localhost/api/subscription/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.can_simulate', false)
            ->assertJsonPath('data.can_download_pdf', true);
    }

    public function test_ipn_routes_by_platform_xid_and_validates_auth_direction_amount_reference_currency_and_duplicates(): void
    {
        $tenant = $this->makeTenant('saas-ipn');
        $owner = $this->addMember($tenant, 'owner');
        $plan = $this->plan();
        $invoice = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-IPN001',
            'amount' => 200000,
            'subtotal' => 200000,
            'kind' => 'plan_change',
            'plan_id' => $plan->id,
            'billing_start' => now()->toDateString(),
            'billing_end' => now()->addMonthNoOverflow()->toDateString(),
            'expires_at' => now()->addDay(),
        ]);

        $base = [
            'transfer_type' => 'credit',
            'transaction_id' => 'saas-ipn-1',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => '0123456789',
            'amount' => '200000.00',
            'currency' => 'VND',
            'content' => 'Thanh toan '.$invoice->invoice_number,
        ];
        $headers = ['Authorization' => 'Apikey saas-ipn-key'];

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', $base)->assertUnauthorized();
        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', $base, ['Authorization' => 'Apikey wrong'])->assertUnauthorized();

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transfer_type' => 'debit']), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['bank_account_xid' => Str::uuid()->toString()]), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-account', 'account_number' => '9999999999']), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-currency', 'currency' => 'USD']), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-under', 'amount' => 199999]), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-fraction', 'amount' => '200000.50']), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-wrong-ref', 'content' => 'Thanh toan INV-202612-WRONG1']), $headers)
            ->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $secondInvoice = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-IPN002',
            'amount' => 200000,
            'subtotal' => 200000,
            'expires_at' => now()->addDay(),
        ]);
        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, [
            'transaction_id' => 'saas-ipn-ambiguous',
            'content' => 'Thanh toan '.$invoice->invoice_number.' va '.$secondInvoice->invoice_number,
        ]), $headers)->assertOk();
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('pending', $secondInvoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $issues = SaasPaymentReconciliation::query()->pluck('issue')->all();
        $this->assertContains('currency_mismatch', $issues);
        $this->assertContains('underpaid', $issues);
        $this->assertContains('invalid_amount', $issues);

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', $base, $headers)
            ->assertOk()->assertExactJson(['success' => true]);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $invoice->id)->where('type', 'payment')->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->where('status', 'active')->count());

        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', $base, $headers)->assertOk();
        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', array_replace($base, ['transaction_id' => 'saas-ipn-2']), $headers)->assertOk();
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $invoice->id)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, SaasGatewayEvent::query()
            ->where('provider', SaasBankHubService::IPN_PROVIDER)
            ->where('event_id', 'saas-ipn-1')
            ->count());
    }

    public function test_merchant_paid_invoice_pdf_is_authorized_and_contains_vietnamese_service_invoice_content(): void
    {
        $tenant = $this->makeTenant('saas-pdf', 'Cửa hàng Nếp Nhà');
        $owner = $this->addMember($tenant, 'owner');
        $admin = $this->addMember($tenant, 'admin');
        $outsider = User::factory()->create();
        $plan = $this->plan('Gói Chuyên Nghiệp', 250000);
        $invoice = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-PDF001',
            'subtotal' => 250000,
            'discount_amount' => 25000,
            'amount' => 225000,
            'coupon_code' => 'SAVE10',
            'status' => 'paid',
            'transaction_id' => 'SBX-TX-001',
            'paid_at' => now(),
            'billing_start' => '2026-12-01',
            'billing_end' => '2027-01-01',
        ]);
        $unpaid = $this->invoice($tenant, $plan, [
            'invoice_number' => 'INV-202612-UNPAID',
            'status' => 'pending',
            'expires_at' => now()->addDay(),
        ])->fresh();

        Sanctum::actingAs($owner);
        $this->getJson("http://localhost/api/subscription/invoices/{$unpaid->id}/pdf")
            ->assertStatus(409)->assertJsonPath('code', 'invoice_not_paid');

        Sanctum::actingAs($outsider);
        $this->get("http://localhost/api/subscription/invoices/{$invoice->id}/pdf")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->get("http://localhost/api/subscription/invoices/{$invoice->id}/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        Sanctum::actingAs($owner);
        $response = $this->get("http://localhost/api/subscription/invoices/{$invoice->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('DejaVuSans', $response->getContent());

        $text = $this->decodedPdfText($response->getContent());
        $this->assertStringContainsString('Hóa đơn dịch vụ', $text);
        $this->assertStringContainsString('SANDBOX', $text);
        $this->assertStringContainsString('Cửa hàng Nếp Nhà', $text);
        $this->assertStringContainsString('Gói Chuyên Nghiệp', $text);
        $this->assertStringContainsString('INV-202612-PDF001', $text);
        $this->assertStringContainsString('225.000', $text);
        $this->assertStringContainsString('25.000', $text);
        $this->assertStringContainsString('SAVE10', $text);
        $this->assertStringNotContainsString('Thuế GTGT', $text);
    }

    private function makeTenant(string $id, string $storeName = 'Shop'): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => 'active',
            'store_name' => $storeName,
        ]));
    }

    private function addMember(Tenant $tenant, string $role): User
    {
        $user = User::factory()->create();
        UserTenant::create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'role' => $role]);

        return $user;
    }

    private function plan(string $name = 'Pro', float $price = 250000): Plan
    {
        return Plan::create([
            'name' => $name,
            'slug' => 'plan-'.Str::lower(Str::random(6)),
            'price' => $price,
            'interval' => 'month',
            'is_active' => true,
        ]);
    }

    private function invoice(Tenant $tenant, Plan $plan, array $attributes = []): PlatformInvoice
    {
        return PlatformInvoice::create(array_merge([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'invoice_number' => 'INV-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
            'kind' => 'manual',
            'subtotal' => 250000,
            'discount_amount' => 0,
            'amount' => 250000,
            'currency' => 'VND',
            'environment' => 'sandbox',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ], $attributes));
    }

    private function decodedPdfText(string $pdf): string
    {
        $streams = '';
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }
                if ($decoded !== false && strlen($decoded) < 100000
                    && (str_contains($decoded, 'BT') || str_contains($decoded, 'TJ'))) {
                    $streams .= $decoded;
                }
            }
        }

        $text = '';
        if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $streams, $strings)) {
            foreach ($strings[1] as $string) {
                $bytes = preg_replace('/\\\\([()\\\\])/', '$1', $string);
                if (is_string($bytes) && str_contains($bytes, "\0")) {
                    $text .= mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                } elseif (is_string($bytes)) {
                    $text .= $bytes;
                }
                $text .= ' ';
            }
        }

        return $text;
    }
}
