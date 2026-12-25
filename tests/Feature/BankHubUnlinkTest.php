<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class BankHubUnlinkTest extends TenantApiTestCase
{
    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    private const PATH = 'admin/payments/sepay-bank-hub';

    private const URL = 'https://bankhub.sepay.vn/link/example-unlink';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'client_id' => 'synthetic-client',
            'client_secret' => 'synthetic-secret',
            'ipn_key' => 'synthetic-ipn',
        ]]);

        Http::preventStrayRequests();
    }

    public function test_owner_starts_hosted_unlink_without_changing_connection_and_syncs_only_verified_provider_state(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $record = $this->providerAccount($connection);
        $pending = $this->payment($connection, now()->subMinute());
        $paid = $this->payment($connection, now()->addMinutes(10));
        $paid->update(['transaction_id' => 'TX-PAID-TEST', 'paid_at' => now()]);
        $paid->order->update(['financial_status' => 'paid']);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token'], 201),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => [$record]])
                ->push(['data' => [$record]])
                ->push(['data' => [array_replace($record, ['active' => '0', 'bank_api_connected' => '0'])]])
                ->push(['data' => []]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => self::URL], 201),
        ]);

        $before = $connection->fresh()->getAttributes();
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => ['hosted_link_url' => self::URL]]);
        $this->assertSame($before, $connection->fresh()->getAttributes());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request->method() === 'POST'
            && $request->data() === [
                'company_xid' => $connection->company_xid,
                'purpose' => 'UNLINK_BANK_ACCOUNT',
                'bank_account_xid' => $connection->account_xid,
                'is_mobile_app' => 0,
                'language' => 'vi',
            ]);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/company/')
            || str_contains($request->url(), '/transaction/'));

        // Cancelled/unfinished hosted flow must leave a still-active account linked.
        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.last_four', '6789');
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', true);

        // Provider deactivation and subsequent absence are authoritative, idempotent.
        $this->getJson($this->adminUrl(self::PATH))->assertOk()->assertExactJson([
            'data' => ['enabled' => true, 'account' => null],
        ]);
        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account', null);
        $this->assertDatabaseHas('bank_hub_connections', [
            'id' => $connection->id,
            'tenant_id' => $tenant->id,
            'company_xid' => $connection->company_xid,
            'account_xid' => null,
        ]);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', false);

        $this->assertSame($connection->account_xid, $pending->fresh()->account_xid);
        $this->assertSame('pending', $pending->order->fresh()->financial_status);
        $this->assertSame('TX-PAID-TEST', $paid->fresh()->transaction_id);
        $this->assertSame('paid', $paid->order->fresh()->financial_status);
        $this->assertDatabaseCount('bank_hub_payments', 2);

        // A late IPN still routes by the retained connection ID and immutable payment snapshot.
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), [
            'transfer_type' => 'credit',
            'transaction_id' => 'TX-LATE-AFTER-UNLINK',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'amount' => 240000,
            'content' => $pending->transfer_code,
        ], ['Authorization' => 'Apikey synthetic-ipn'])->assertOk();
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $pending->order_id,
            'issue' => 'late',
            'transaction_id' => 'TX-LATE-AFTER-UNLINK',
        ]);
        $this->assertSame('pending', $pending->order->fresh()->financial_status);
    }

    public function test_current_unexpired_pending_qr_blocks_unlink_without_contacting_provider(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $pending = $this->payment($connection, now()->addMinutes(10));

        Http::fake([]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertConflict();
        Http::assertNothingSent();
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
        $this->assertNull($pending->fresh()->transaction_id);
    }

    public function test_staff_and_foreign_or_tampered_account_are_denied(): void
    {
        [$tenant] = $this->actingAsTenantRole('staff');
        $foreign = $this->connection($tenant->id, '9876543210');
        Http::fake([]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertForbidden();

        [$ownerTenant] = $this->actingAsTenantRole('owner');
        $connection = $this->connection($ownerTenant->id);
        // The staff fixture already owns a record; the foreign connection is not accessible to this owner.
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [
            'bank_account_xid' => $foreign->account_xid,
            'company_xid' => $foreign->company_xid,
            'tenant_id' => $tenant->id,
            'account_number' => $foreign->account_number,
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'bank_account_xid', 'company_xid', 'tenant_id', 'account_number',
        ]);
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertForbidden();
        Http::assertNothingSent();
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
        $this->assertSame($foreign->account_xid, $foreign->fresh()->account_xid);
    }

    public function test_provider_must_confirm_exact_company_and_current_account_without_fallback(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $anotherAccount = array_replace($this->providerAccount($connection), ['xid' => Str::uuid()->toString()]);
        $foreignAccount = array_replace($this->providerAccount($connection), ['company_xid' => Str::uuid()->toString()]);
        $inactive = array_replace($this->providerAccount($connection), ['active' => '0']);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()->push(['data' => [$anotherAccount]])
                ->push(['data' => [$foreignAccount]])->push(['data' => [$inactive]]),
        ]);

        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertConflict();
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertStatus(502);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertConflict();
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/link-token/create'));
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
    }

    public function test_provider_failure_and_invalid_hosted_links_do_not_clear_or_expose_account(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::response(['data' => [$this->providerAccount($connection)]]),
            self::BASE_URL.'/link-token/create' => Http::sequence()
                ->push(['message' => 'provider rejected'], 400)
                ->push(['hosted_link_url' => 'https://bankhub.sepay.vn.evil.example/link'], 201)
                ->push(['hosted_link_url' => ['unexpected']], 201)
                ->push(['code' => 400, 'hosted_link_url' => self::URL], 201),
        ]);

        foreach (range(1, 4) as $attempt) {
            $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertStatus(502);
            $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
        }
    }

    public function test_incomplete_or_malformed_provider_status_never_clears_existing_connection(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $record = $this->providerAccount($connection);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => null])
                ->push(['data' => ['unexpected' => $record]])
                ->push(['data' => [array_replace($record, ['active' => 'unknown'])]])
                ->push(['data' => [], 'meta' => ['has_more' => false, 'total' => 1]])
                ->push(['message' => 'provider unavailable'], 503),
        ]);

        $before = $connection->fresh()->getAttributes();
        foreach (range(1, 5) as $attempt) {
            $this->getJson($this->adminUrl(self::PATH))->assertStatus(502);
            $this->assertSame($before, $connection->fresh()->getAttributes());
        }
    }

    public function test_current_account_on_a_later_provider_page_is_not_replaced_or_cleared(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $other = array_replace($this->providerAccount($connection), ['xid' => Str::uuid()->toString()]);
        $record = $this->providerAccount($connection);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => [$other], 'meta' => ['has_more' => true, 'total' => 2]])
                ->push(['data' => [$record], 'meta' => ['has_more' => false, 'total' => 2]]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => self::URL], 201),
        ]);

        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['bank_account_xid'] === $connection->account_xid);
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
    }

    public function test_disabled_or_unlinked_shop_does_not_create_an_unlink_session(): void
    {
        $this->actingAsTenantRole();
        Http::fake([]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertConflict();

        config(['services.sepay_bank_hub.enabled' => false]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertStatus(503);
        Http::assertNothingSent();
    }

    private function connection(string $tenantId, string $accountNumber = '0123456789'): BankHubConnection
    {
        return BankHubConnection::create([
            'tenant_id' => $tenantId,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => $accountNumber,
            'account_holder' => 'SYNTHETIC HOLDER',
            'accounts_checked_at' => now(),
        ]);
    }

    private function providerAccount(BankHubConnection $connection): array
    {
        return [
            'company_xid' => $connection->company_xid,
            'xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'brand_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder_name' => $connection->account_holder,
            'active' => '1',
            'bank_api_connected' => '1',
        ];
    }

    private function payment(BankHubConnection $connection, \DateTimeInterface $expiresAt): BankHubPayment
    {
        $order = Order::create([
            'order_number' => 'ORD-UNLINK-'.Str::random(10),
            'customer_name' => 'Synthetic Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ]);

        return $order->bankHubPayment()->create([
            'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(bin2hex(random_bytes(8))),
            'token_hash' => hash('sha256', Str::random(48)),
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
            'amount_vnd' => 240000,
            'expires_at' => $expiresAt,
        ]);
    }
}
