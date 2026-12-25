<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BankHubIpnController;
use App\Http\Controllers\Api\SuperAdmin\UnmatchedPaymentController;
use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentNotification;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TenantApiTestCase;

class BankHubCheckoutTest extends TenantApiTestCase
{
    private const ADMIN_PATH = 'admin/payments/sepay-bank-hub';

    private const CHECKOUT_PATH = 'checkout/sepay-bank-hub';

    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'simulation_enabled' => true,
            'client_id' => 'sandbox-id',
            'client_secret' => 'sandbox-secret',
            'ipn_key' => 'sandbox-ipn-key',
        ]]);
    }

    #[DataProvider('directQrBanks')]
    public function test_linked_shop_creates_a_qr_order_and_confirms_a_matching_deposit_once(string $bankBin, string $bankName, string $type, string $prefix): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $companyId = Str::uuid()->toString();
        $accountId = Str::uuid()->toString();
        $hostedLink = 'https://bankhub.sepay.vn/link/'.Str::uuid();

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/company?*' => Http::response(['data' => []]),
            self::BASE_URL.'/company/create' => Http::response(['data' => ['xid' => $companyId]], 201),
            self::BASE_URL.'/company/edit/'.$companyId => Http::response(['code' => 200]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => $hostedLink], 201),
            self::BASE_URL.'/bank-account?*' => Http::response(['data' => [[
                'company_xid' => $companyId,
                'xid' => $accountId,
                'bank_bin' => $bankBin,
                'brand_name' => $bankName,
                'account_type' => $type,
                'account_number' => '0123456789',
                'account_holder_name' => 'NGUYEN VAN A',
                'active' => '1',
                'bank_api_connected' => '1',
            ]]]),
        ]);

        $this->postJson($this->adminUrl(self::ADMIN_PATH.'/link'))->assertOk()->assertJsonPath('data.hosted_link_url', $hostedLink);
        $this->getJson($this->adminUrl(self::ADMIN_PATH))->assertOk()->assertJsonPath('data.account.last_four', '6789')
            ->assertJsonPath('data.account.bank_name', $bankName)
            ->assertJsonPath('data.account.qr_status', 'ready');
        $this->assertDatabaseHas('bank_hub_connections', ['tenant_id' => $tenant->id, 'account_xid' => $accountId]);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/company/edit/'.$companyId
            && $request['transaction_amount'] === 'Unlimited');
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['company_xid'] === $companyId && $request['purpose'] === 'LINK_BANK_ACCOUNT');

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))
            ->assertOk()->assertExactJson(['data' => ['available' => true]]);
        $payload = $this->checkoutPayload();
        $checkoutHeaders = ['Idempotency-Key' => 'bank-hub-checkout-test'];
        $checkout = $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $checkoutHeaders)
            ->assertCreated()->assertJsonPath('data.payment_method', 'banking');
        $token = $checkout->json('meta.bank_hub_payment_token');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $checkoutHeaders)
            ->assertCreated()->assertJsonPath('meta.bank_hub_payment_token', $token);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('carts', 0);
        $this->assertDatabaseHas('product_variants', ['sku' => 'BANK-QR', 'stock_quantity' => 3]);
        $this->assertDatabaseCount('bank_hub_payments', 1);

        $payment = BankHubPayment::query()->sole();
        $this->assertSame(hash('sha256', $token), $payment->token_hash);
        $orderId = $payment->order_id;
        $statusUrl = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/status');
        $statusHeaders = ['X-Payment-Token' => $token];
        $this->getJson($statusUrl)->assertNotFound();
        $this->getJson($statusUrl, ['X-Payment-Token' => str_repeat('0', 64)])->assertNotFound();
        $status = $this->getJson($statusUrl, $statusHeaders)
            ->assertOk()
            ->assertJsonPath('data.order_number', $checkout->json('data.order_number'))
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_simulate', true)
            ->assertJsonPath('data.amount_vnd', 240000)
            ->assertJsonMissingPath('data.customer_phone');
        $qr = parse_url($status->json('data.qr_url'));
        parse_str($qr['query'], $qrFields);
        $this->assertSame('vietqr.app', $qr['host']);
        $this->assertSame('0123456789', $qrFields['acc']);
        $this->assertSame($bankBin, $qrFields['bank']);
        $this->assertSame('240000', $qrFields['amount']);
        $this->assertSame($prefix.$payment->transfer_code, $qrFields['des']);
        $this->assertSame($qrFields['des'], $status->json('data.transfer_code'));

        $this->putJson($this->adminUrl('admin/orders/'.$orderId.'/status'), ['financial_status' => 'paid'])->assertUnprocessable();
        $ipn = [
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'sandbox-transaction-1',
            'amount' => 240000,
            'content' => $prefix.$payment->transfer_code,
        ];

        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $ipn)->assertUnauthorized();
        $this->notify(array_replace($ipn, ['amount' => 239999]));
        $this->notify(array_replace($ipn, ['bank_account_xid' => Str::uuid()->toString()]));
        $this->notify(array_replace($ipn, ['transfer_type' => 'debit']));
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'financial_status' => 'pending']);

        $this->notify($ipn);
        $this->notify($ipn);
        $this->getJson($this->adminUrl('admin/orders/'.$orderId))->assertOk()
            ->assertJsonPath('data.financial_status', 'paid')->assertJsonPath('data.uses_bank_hub', true);
        $this->assertDatabaseHas('bank_hub_payments', ['order_id' => $orderId, 'transaction_id' => $ipn['transaction_id']]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $orderId,
            'event' => 'paid',
            'reference' => $ipn['transaction_id'],
        ]);
        $this->assertDatabaseCount('bank_hub_payments', 1);
        $this->getJson($statusUrl, $statusHeaders)->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.qr_url', null)
            ->assertJsonPath('data.can_simulate', false);
    }

    public static function directQrBanks(): array
    {
        return [
            'MB personal' => ['970422', 'MBBank', 'individual', ''],
            'ACB enterprise' => ['970416', 'ACB', 'enterprise', ''],
            'TPBank personal' => ['970423', 'TPBank', 'individual', ''],
            'TPBank household' => ['970423', 'TPBank', 'business_household', ''],
            'TPBank enterprise' => ['970423', 'TPBank', 'enterprise', ''],
            'Sacombank personal' => ['970403', 'Sacombank', 'individual', ''],
            'Sacombank household' => ['970403', 'Sacombank', 'business_household', ''],
            'VPBank personal' => ['970432', 'VPBank', 'individual', ''],
            'VietinBank personal' => ['970415', 'VietinBank', 'individual', 'SEVQR '],
            'VietinBank household' => ['970415', 'VietinBank', 'business_household', 'SEVQR '],
        ];
    }

    public function test_linked_va_only_shop_cannot_create_banking_order(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $connection->update([
            'bank_bin' => '970448',
            'bank_name' => 'OCB',
            'qr_status' => 'virtual_account_required',
        ]);
        Http::preventStrayRequests();
        Http::fake([]);
        $payload = $this->checkoutPayload();

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))
            ->assertOk()->assertJsonPath('data.available', false);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertDatabaseHas('carts', ['session_id' => $payload['session_id']]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bank_hub_payments', 0);
        Http::assertNothingSent();
    }

    public function test_unlinked_shop_rejects_banking_and_unsupported_methods_without_consuming_the_cart(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        Http::preventStrayRequests();
        $payload = $this->checkoutPayload();

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))
            ->assertOk()->assertExactJson(['data' => ['available' => false]]);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_replace($payload, ['payment_method' => 'vnpay']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertDatabaseHas('carts', ['session_id' => $payload['session_id']]);
        $this->assertDatabaseHas('product_variants', ['sku' => 'BANK-QR', 'stock_quantity' => 5]);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_staff_cannot_manage_bank_hub(): void
    {
        $this->actingAsTenantRole('staff');
        Http::preventStrayRequests();

        $this->getJson($this->adminUrl(self::ADMIN_PATH))->assertForbidden();
        $this->postJson($this->adminUrl(self::ADMIN_PATH.'/link'))->assertForbidden();
    }

    public function test_cancelled_order_does_not_accept_a_late_deposit(): void
    {
        [$tenant] = $this->actingAsTenantRole();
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

        $payment = $this->existingPayment($connection);
        $id = $payment->order_id;

        $this->putJson($this->adminUrl('admin/orders/'.$id.'/status'), ['status' => 'cancelled'])->assertOk();
        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'late-sandbox-deposit',
            'amount' => 240000,
            'payment_code' => $payment->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'cancelled', 'financial_status' => 'pending']);
    }

    #[DataProvider('simulationBanks')]
    public function test_sandbox_simulation_posts_the_persisted_payment_and_only_ipn_marks_it_paid(string $bankBin, string $bankName, string $prefix): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $accountId = Str::uuid()->toString();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => $accountId,
            'bank_bin' => $bankBin,
            'qr_status' => 'ready',
            'bank_name' => $bankName,
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
        $token = str_repeat('a', 64);
        $payment = $this->existingPayment($connection, $token);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response(['code' => 200, 'data' => ['id' => 'SIM-REF-1']], 201),
        ]);

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body)->assertNotFound();
        $this->postJson($url, $body, ['X-Payment-Token' => str_repeat('0', 64)])->assertNotFound();
        $this->postJson($url, ['order_number' => 'ORD-OTHER'], $headers)->assertNotFound();
        [, , $otherDomain] = $this->actingAsTenantRole();
        $this->postJson($this->tenantUrl($otherDomain, self::CHECKOUT_PATH.'/simulate'), $body, $headers)->assertNotFound();

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', true);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status').'?order_number=WRONG', $headers)
            ->assertNotFound();

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.simulation_state', 'accepted')
            ->assertJsonPath('data.simulation_reference', 'SIM-REF-1');
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('bank_hub_payments', [
            'order_id' => $payment->order_id,
            'simulation_state' => 'accepted',
            'simulation_reference' => 'SIM-REF-1',
        ]);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/transaction/create'
            && $request['bank_account_xid'] === $accountId
            && $request['transfer_type'] === 'credit'
            && (int) $request['amount'] === 240000
            && $request['transaction_content'] === $prefix.$payment->transfer_code);

        $this->travel(31)->seconds();
        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.simulation_state', 'accepted')
            ->assertJsonPath('data.simulation_reference', 'SIM-REF-1');
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.simulation_state', 'accepted')
            ->assertJsonPath('data.simulation_reference', 'SIM-REF-1')
            ->assertJsonPath('data.can_simulate', false);
        Http::assertSentCount(2);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'sandbox-simulated-1',
            'amount' => 240000,
            'content' => $prefix.$payment->transfer_code,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $payment->order_id,
            'event' => 'paid',
            'reference' => 'sandbox-simulated-1',
        ]);
        $this->postJson($url, $body, $headers)->assertNotFound();
    }

    public static function simulationBanks(): array
    {
        return [
            'MB' => ['970422', 'MBBank', ''],
            'VietinBank' => ['970415', 'VietinBank', 'SEVQR '],
        ];
    }

    public function test_sandbox_simulation_gate_follows_the_config_flag_and_allows_retry(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'qr_status' => 'ready',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
        $token = str_repeat('b', 64);
        $payment = $this->existingPayment($connection, $token);
        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::sequence()
                ->push(['message' => 'invalid simulation request'], 422)
                ->push(['code' => 200, 'data' => ['id' => 'SIM-REF-RETRY']], 201),
        ]);

        config(['services.sepay_bank_hub.simulation_enabled' => false]);
        $this->postJson($url, $body, $headers)->assertNotFound();
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', false);

        config(['services.sepay_bank_hub.simulation_enabled' => true]);
        $this->app['env'] = 'production';
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', true);
        $this->postJson($url, $body, $headers)->assertStatus(502);
        $this->app['env'] = 'testing';

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)->assertJsonPath('data.duplicate', false);

        $creates = collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/transaction/create');
        $this->assertCount(2, $creates);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);

        $statusUrl = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/status');
        $payment->order->update(['financial_status' => 'refunded']);
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);

        $payment->order->update(['financial_status' => 'pending']);
        $connection->update(['account_xid' => Str::uuid()->toString()]);
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);
        $this->postJson($url, $body, $headers)->assertNotFound();

        $connection->delete();
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);
    }

    public function test_non_whole_vnd_is_rejected_to_reconciliation_without_paying(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $payment = $this->existingPayment($connection);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'transaction_id' => 'fractional-vnd-1',
            'amount' => 240000.5,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->assertNull($payment->fresh()->transaction_id);
        $this->assertDatabaseHas('payment_reconciliations', [
            'source' => 'bank_hub_ipn',
            'issue' => 'invalid_amount',
            'transaction_id' => 'fractional-vnd-1',
            'received_dong' => null,
        ]);
        $this->assertDatabaseHas('payment_notifications', [
            'transaction_id' => 'fractional-vnd-1',
            'issue' => 'invalid_amount',
            'received_dong' => null,
        ]);
    }

    public function test_duplicate_replay_and_second_deposit_are_distinguished(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $payment = $this->existingPayment($connection);
        $base = [
            'transfer_type' => 'credit',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'amount' => 240000,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ];

        $this->notify($base + ['transaction_id' => 'deposit-tx-1']);
        $this->notify($base + ['transaction_id' => 'deposit-tx-1']);
        $this->notify($base + ['transaction_id' => 'deposit-tx-2']);

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->assertDatabaseHas('bank_hub_payments', ['order_id' => $payment->order_id, 'transaction_id' => 'deposit-tx-1']);
        $this->assertDatabaseHas('payment_reconciliations', ['issue' => 'duplicate', 'transaction_id' => 'deposit-tx-1']);
        $this->assertDatabaseHas('payment_reconciliations', ['issue' => 'second_deposit', 'transaction_id' => 'deposit-tx-2']);
        $this->assertDatabaseHas('payment_notifications', ['transaction_id' => 'deposit-tx-1', 'issue' => 'processed']);
        $this->assertDatabaseHas('payment_notifications', ['transaction_id' => 'deposit-tx-2', 'issue' => 'second_deposit']);
    }

    public function test_cross_tenant_notification_replay_cannot_pay_the_second_shop(): void
    {
        [$tenantA] = $this->actingAsTenantRole();
        [$tenantB] = $this->actingAsTenantRole();
        $connectionA = $this->bankConnection($tenantA->id);
        $connectionB = $this->bankConnection($tenantB->id);
        $paymentA = $this->existingPayment($connectionA, null, 'ORD-CROSS-A');
        $paymentB = $this->existingPayment($connectionB, null, 'ORD-CROSS-B');

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $connectionA->account_xid,
            'account_number' => $connectionA->account_number,
            'transaction_id' => 'global-deposit-1',
            'amount' => 240000,
            'content' => 'Thanh toan '.$paymentA->transfer_code,
        ]);
        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $connectionB->account_xid,
            'account_number' => $connectionB->account_number,
            'transaction_id' => 'global-deposit-1',
            'amount' => 240000,
            'content' => 'Thanh toan '.$paymentB->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $paymentA->order_id, 'financial_status' => 'paid']);
        $this->assertDatabaseHas('orders', ['id' => $paymentB->order_id, 'financial_status' => 'pending']);
        $this->assertNull($paymentB->fresh()->transaction_id);
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $paymentB->order_id,
            'issue' => 'duplicate',
            'transaction_id' => 'global-deposit-1',
        ]);
        $this->assertDatabaseCount('payment_notifications', 1);

        PaymentNotification::create([
            'provider' => 'sepay_bank_hub',
            'transaction_id' => 'global-deposit-inflight',
            'transfer_type' => 'credit',
            'issue' => 'received',
            'tenant_id' => $tenantA->id,
            'received_dong' => 240000,
            'status' => PaymentNotification::OPEN,
        ]);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $connectionB->account_xid,
            'account_number' => $connectionB->account_number,
            'transaction_id' => 'global-deposit-inflight',
            'amount' => 240000,
            'content' => 'Thanh toan '.$paymentB->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $paymentB->order_id, 'financial_status' => 'pending']);
        $this->assertNull($paymentB->fresh()->transaction_id);
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $paymentB->order_id,
            'issue' => 'duplicate',
            'transaction_id' => 'global-deposit-inflight',
        ]);
        $this->assertDatabaseCount('payment_notifications', 2);
    }

    public function test_unmatched_ipn_is_masked_in_central_inbox_for_superadmin_only(): void
    {
        $this->actingAsTenantRole();

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => Str::uuid()->toString(),
            'account_number' => '9999999999',
            'transaction_id' => 'unmatched-secret-tx',
            'amount' => 240000,
            'content' => 'SECRET RAW CONTENT BH999X0123456789ABCDEF',
        ]);

        $notification = PaymentNotification::query()->where('transaction_id', 'unmatched-secret-tx')->sole();
        $this->assertNull($notification->tenant_id);
        $this->assertSame('unmatched_reference', $notification->issue);
        $this->assertSame('9999', $notification->received_account_last4);
        $this->assertStringNotContainsString('9999999999', json_encode($notification->payload));
        $this->assertStringNotContainsString('SECRET RAW CONTENT', json_encode($notification->payload));

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $request = HttpRequest::create('/api/superadmin/unmatched-payments', 'GET', ['per_page' => 50]);
        $request->setUserResolver(fn () => $superadmin);
        $payload = app(UnmatchedPaymentController::class)->index($request)->getData(true);

        $this->assertSame('unmatched-secret-tx', $payload['data'][0]['transaction_id']);
        $this->assertSame('9999', $payload['data'][0]['received_account_last4']);
        $this->assertStringNotContainsString('9999999999', json_encode($payload));
        $this->assertStringNotContainsString('SECRET RAW CONTENT', json_encode($payload));

        $merchant = User::factory()->create(['is_super_admin' => false]);
        $request->setUserResolver(fn () => $merchant);
        $this->expectException(HttpException::class);
        app(UnmatchedPaymentController::class)->index($request);
    }

    public function test_provider_simulation_malformed_success_is_uncertain_and_not_retried(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $token = str_repeat('c', 64);
        $payment = $this->existingPayment($connection, $token);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response(['unexpected' => true], 201),
        ]);

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body, $headers)->assertStatus(502);
        $this->assertNotNull($payment->fresh()->simulation_requested_at);
        $this->assertSame('uncertain', $payment->fresh()->simulation_state);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.simulation_state', 'uncertain')
            ->assertJsonPath('data.can_simulate', false);

        $this->travel(31)->seconds();
        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.simulation_state', 'uncertain');

        $creates = collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/transaction/create');
        $this->assertCount(1, $creates);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
    }

    public function test_server_error_and_timeout_are_uncertain_and_never_post_again_after_30_seconds(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $payments = [];
        $calls = 0;

        foreach (['e', 'f'] as $index => $char) {
            $token = str_repeat($char, 64);
            $payments[] = [$this->existingPayment($connection, $token, 'ORD-UNCERTAIN-'.$index), $token];
        }

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$calls) {
            if ($request->url() === self::BASE_URL.'/token') {
                return Http::response(['access_token' => 'sandbox-token'], 201);
            }

            $calls++;
            if ($calls === 1) {
                return Http::response(['message' => 'server error'], 500);
            }

            throw new ConnectionException('timeout');
        });

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');

        foreach ($payments as [$payment, $token]) {
            $headers = ['X-Payment-Token' => $token];
            $body = ['order_number' => $payment->order->order_number];

            $this->postJson($url, $body, $headers)->assertStatus(502);
            $this->assertSame('uncertain', $payment->fresh()->simulation_state);
            $this->travel(31)->seconds();

            $this->postJson($url, $body, $headers)
                ->assertStatus(202)
                ->assertJsonPath('data.duplicate', true)
                ->assertJsonPath('data.simulation_state', 'uncertain');
            $this->assertSame('uncertain', $payment->fresh()->simulation_state);
        }

        $this->assertSame(2, $calls);
        $this->assertDatabaseHas('orders', ['id' => $payments[0][0]->order_id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('orders', ['id' => $payments[1][0]->order_id, 'financial_status' => 'pending']);
    }

    public function test_expired_qr_reports_expired_status_and_late_ipn_is_reconciled(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $token = str_repeat('d', 64);
        $payment = $this->existingPayment($connection, $token);
        $payment->update(['expires_at' => now()->subMinute()]);

        $status = $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), ['X-Payment-Token' => $token])
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.qr_url', null)
            ->assertJsonPath('data.can_simulate', false);
        $this->assertSame($payment->expires_at->toIso8601String(), $status->json('data.expires_at'));

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'transaction_id' => 'late-expired-tx',
            'amount' => 240000,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('payment_reconciliations', ['issue' => 'late', 'transaction_id' => 'late-expired-tx']);
        $this->assertDatabaseHas('payment_notifications', ['transaction_id' => 'late-expired-tx', 'issue' => 'late']);
    }

    public function test_sepay_201_response_with_transaction_id_persists_reference_without_marking_paid(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $token = str_repeat('1', 64);
        $payment = $this->existingPayment($connection, $token, 'ORD-SEPAY-201');
        $transactionId = Str::uuid()->toString();

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response([
                'code' => 201,
                'message' => 'success',
                'data' => [
                    'transaction_id' => $transactionId,
                    'reference_number' => 'REF-201-IGNORED',
                ],
            ], 201),
        ]);

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.simulation_state', 'accepted')
            ->assertJsonPath('data.simulation_reference', $transactionId);

        $payment->refresh();
        $this->assertSame($transactionId, $payment->simulation_reference);
        $this->assertSame('accepted', $payment->simulation_state);
        $this->assertNull($payment->transaction_id);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.simulation_reference', $transactionId);
    }

    public function test_sepay_201_without_code_requires_transaction_evidence_and_rejects_contradictory_errors(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $accepted = $this->existingPayment($connection, str_repeat('2', 64), 'ORD-NO-CODE');
        $contradiction = $this->existingPayment($connection, str_repeat('3', 64), 'ORD-CONTRADICTION');
        $http200 = $this->existingPayment($connection, str_repeat('4', 64), 'ORD-HTTP-200');
        $malformed = $this->existingPayment($connection, str_repeat('5', 64), 'ORD-MALFORMED');
        $acceptedTx = Str::uuid()->toString();
        $contradictionTx = Str::uuid()->toString();
        $contradictionCalls = 0;

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$contradictionCalls, $accepted, $contradiction, $http200, $acceptedTx, $contradictionTx) {
            if ($request->url() === self::BASE_URL.'/token') {
                return Http::response(['access_token' => 'sandbox-token'], 201);
            }

            return match ($request['transaction_content']) {
                $accepted->transfer_code => Http::response(['data' => ['transaction_id' => $acceptedTx]], 201),
                $contradiction->transfer_code => ++$contradictionCalls === 1
                    ? Http::response(['code' => 400, 'message' => 'invalid'], 201)
                    : Http::response(['code' => 201, 'data' => ['transaction_id' => $contradictionTx]], 201),
                $http200->transfer_code => Http::response(['data' => ['transaction_id' => Str::uuid()->toString()]], 200),
                default => Http::response(['code' => 201, 'data' => ['transaction_id' => ['invalid']]], 201),
            };
        });

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');

        $this->postJson($url, ['order_number' => $accepted->order->order_number], ['X-Payment-Token' => str_repeat('2', 64)])
            ->assertStatus(202)
            ->assertJsonPath('data.simulation_reference', $acceptedTx);
        $this->assertNull($accepted->fresh()->transaction_id);
        $this->assertDatabaseHas('orders', ['id' => $accepted->order_id, 'financial_status' => 'pending']);

        $contradictionHeaders = ['X-Payment-Token' => str_repeat('3', 64)];
        $contradictionBody = ['order_number' => $contradiction->order->order_number];
        $this->postJson($url, $contradictionBody, $contradictionHeaders)->assertStatus(502);
        $contradiction->refresh();
        $this->assertSame('rejected', $contradiction->simulation_state);
        $this->assertNull($contradiction->simulation_requested_at);
        $this->assertNull($contradiction->simulation_reference);
        $this->assertNull($contradiction->transaction_id);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $contradictionHeaders)
            ->assertOk()
            ->assertJsonPath('data.can_simulate', true);
        $this->postJson($url, $contradictionBody, $contradictionHeaders)
            ->assertStatus(202)
            ->assertJsonPath('data.simulation_reference', $contradictionTx);

        $this->postJson($url, ['order_number' => $http200->order->order_number], ['X-Payment-Token' => str_repeat('4', 64)])
            ->assertStatus(502);
        $this->assertSame('uncertain', $http200->fresh()->simulation_state);
        $this->assertNull($http200->fresh()->transaction_id);

        $this->postJson($url, ['order_number' => $malformed->order->order_number], ['X-Payment-Token' => str_repeat('5', 64)])
            ->assertStatus(502);
        $this->assertSame('uncertain', $malformed->fresh()->simulation_state);
        $this->assertNull($malformed->fresh()->transaction_id);
    }

    public function test_ipn_confirmation_during_provider_call_is_not_reported_as_failure(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $token = str_repeat('6', 64);
        $payment = $this->existingPayment($connection, $token, 'ORD-IPN-RACE');
        $ipn = [
            'transfer_type' => 'credit',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'transaction_id' => 'ipn-race-tx',
            'amount' => 240000,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ];

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($ipn) {
            if ($request->url() === self::BASE_URL.'/token') {
                return Http::response(['access_token' => 'sandbox-token'], 201);
            }

            $this->processIpn($ipn);

            return Http::response(['message' => 'server error'], 500);
        });

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.simulation_reference', null);

        $payment->refresh();
        $this->assertSame('ipn-race-tx', $payment->transaction_id);
        $this->assertSame('accepted', $payment->simulation_state);
        $this->assertNull($payment->simulation_reference);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.can_simulate', false);
        $this->postJson($url, $body, $headers)->assertNotFound();
    }

    public function test_sepay_contradictory_4xx_with_transaction_id_is_uncertain_and_not_retried(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->bankConnection($tenant->id);
        $token = str_repeat('7', 64);
        $payment = $this->existingPayment($connection, $token, 'ORD-CONTRADICTION-TX');

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response([
                'code' => 422,
                'data' => ['transaction_id' => Str::uuid()->toString()],
            ], 201),
        ]);

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body, $headers)->assertStatus(502);
        $payment->refresh();
        $this->assertSame('uncertain', $payment->simulation_state);
        $this->assertNull($payment->simulation_reference);
        $this->assertNull($payment->transaction_id);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()
            ->assertJsonPath('data.simulation_state', 'uncertain')
            ->assertJsonPath('data.can_simulate', false);

        $this->travel(31)->seconds();
        $this->postJson($url, $body, $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.simulation_state', 'uncertain');
        $this->assertCount(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/transaction/create'));
    }

    private function bankConnection(string $tenantId): BankHubConnection
    {
        return BankHubConnection::create([
            'tenant_id' => $tenantId,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'qr_status' => 'ready',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
    }

    private function existingPayment(BankHubConnection $connection, ?string $token = null, ?string $orderNumber = null): BankHubPayment
    {
        $order = Order::create([
            'order_number' => $orderNumber ?? 'ORD-BANK-HUB',
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ]);

        return $order->bankHubPayment()->create([
            'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $orderNumber ?? 'ORD-BANK-HUB'), 0, 16)),
            'token_hash' => hash('sha256', $token ?? Str::random(48)),
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
            'amount_vnd' => 240000,
        ]);
    }

    private function notify(array $transaction): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $transaction, [
            'Authorization' => 'Apikey sandbox-ipn-key',
        ])->assertOk()->assertExactJson(['success' => true]);
    }

    private function processIpn(array $transaction): void
    {
        $request = HttpRequest::create('/api/webhooks/sepay-bank-hub', 'POST', $transaction);
        $request->headers->set('Authorization', 'Apikey sandbox-ipn-key');
        $request->headers->set('Accept', 'application/json');

        $response = app(BankHubIpnController::class)($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    private function checkoutPayload(): array
    {
        $product = Product::create(['name' => 'Bank Hub order', 'slug' => 'bank-hub-order']);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'BANK-QR', 'price' => 120000, 'stock_quantity' => 5,
        ]);
        $cart = Cart::create(['session_id' => 'bank-hub-cart']);
        $cart->items()->create(['variant_id' => $variant->id, 'quantity' => 2]);

        return [
            'session_id' => $cart->session_id,
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '0901234567',
            'customer_email' => 'bank-hub@example.test',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
        ];
    }
}
