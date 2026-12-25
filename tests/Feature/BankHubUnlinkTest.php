<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Services\Payment\BankHubService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $targetKey = app(BankHubService::class)->accountKey($connection, $connection->account_xid);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), ['expected_account_key' => $targetKey])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => ['hosted_link_url' => self::URL, 'verification_key' => $targetKey]]);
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
            'data' => ['enabled' => true, 'account' => null, 'active_account_keys' => []],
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
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertConflict();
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

        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertConflict();
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertStatus(502);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertConflict();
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
            $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertStatus(502);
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

        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection))->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['bank_account_xid'] === $connection->account_xid);
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
    }

    public function test_disabled_or_unlinked_shop_does_not_create_an_unlink_session(): void
    {
        $this->actingAsTenantRole();
        Http::fake([]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_account_key');
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), ['expected_account_key' => str_repeat('a', 64)])
            ->assertConflict();

        config(['services.sepay_bank_hub.enabled' => false]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_unlink_target_membership_is_verified_when_another_bank_account_remains(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $connection->update([
            'bank_bin' => '970418',
            'bank_name' => 'BIDV',
            'qr_status' => 'virtual_account_required',
        ]);
        $record = $this->providerAccount($connection);
        $otherId = Str::uuid()->toString();
        $other = array_replace($record, [
            'xid' => $otherId,
            'account_number' => '0000000002',
        ]);
        $bankHub = app(BankHubService::class);
        $targetKey = $bankHub->accountKey($connection, $connection->account_xid);
        $otherKey = $bankHub->accountKey($connection, $otherId);

        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => [$record, $other]])
                ->push(['data' => [$record, $other]])
                ->push(['data' => [$record, $other]])
                ->push(['message' => 'provider temporarily unavailable'], 503)
                ->push(['data' => [array_replace($record, ['active' => false]), $other]])
                ->push(['data' => [$other]]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => self::URL], 201),
        ]);

        $initial = $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.account_key', $targetKey);
        $this->assertEqualsCanonicalizing([$targetKey, $otherKey], $initial->json('data.active_account_keys'));
        $this->assertStringNotContainsString($connection->account_xid, $initial->getContent());
        $this->assertStringNotContainsString($otherId, $initial->getContent());

        $this->postJson($this->adminUrl(self::PATH.'/unlink'), ['expected_account_key' => $targetKey])
            ->assertOk()->assertJsonPath('data.verification_key', $targetKey);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['bank_account_xid'] === $connection->account_xid);

        // A different selected account alone cannot prove the target was unlinked.
        $connection->update(['account_xid' => $otherId, 'account_number' => $other['account_number']]);
        $selectedOther = $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.account_key', $otherKey);
        $this->assertContains($targetKey, $selectedOther->json('data.active_account_keys'));

        $beforeError = $connection->fresh()->getAttributes();
        $this->getJson($this->adminUrl(self::PATH))->assertStatus(502);
        $this->assertSame($beforeError, $connection->fresh()->getAttributes());

        // A deactivated target is no longer active, even while the other account remains.
        $deactivated = $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.account_key', $otherKey);
        $this->assertSame([$otherKey], $deactivated->json('data.active_account_keys'));
        $removed = $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.account_key', $otherKey);
        $this->assertSame([$otherKey], $removed->json('data.active_account_keys'));
        $this->assertSame($otherId, $connection->fresh()->account_xid);
    }

    public function test_unlink_requires_the_confirmed_key_and_rejects_a_stale_selected_account(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $oldKey = $this->unlinkPrecondition($connection);
        Http::fake([]);

        // Old clients without a precondition must fail before any provider request.
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), [])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_account_key');

        // The selected account changed while the confirmation dialog was open.
        $newId = Str::uuid()->toString();
        $connection->update(['account_xid' => $newId]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $oldKey)->assertConflict();
        Http::assertNothingSent();
        $this->assertSame($newId, $connection->fresh()->account_xid);
    }

    public function test_unlink_opaque_precondition_cannot_select_another_tenants_account(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $first = $this->connection($tenant->id);
        $firstKey = app(BankHubService::class)->accountKey($first, $first->account_xid);
        [$otherTenant] = $this->actingAsTenantRole();
        $second = $this->connection($otherTenant->id);
        $this->assertNotSame($firstKey, app(BankHubService::class)->accountKey($second, $first->account_xid));

        Http::fake([]);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), ['expected_account_key' => $firstKey])
            ->assertConflict();
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), ['expected_account_key' => 'not-a-key'])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_account_key');
        Http::assertNothingSent();
        $this->assertSame($second->account_xid, $second->fresh()->account_xid);
    }

    #[DataProvider('linkedButNotQrReady')]
    public function test_non_direct_qr_account_remains_visible_and_can_be_unlinked_without_enabling_checkout(
        string $bankBin,
        string $bankName,
        ?string $type,
        string $expectedStatus,
        bool $apiConnected = true,
    ): void {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
        ]);
        $accountId = Str::uuid()->toString();
        $record = [
            'company_xid' => $connection->company_xid,
            'xid' => $accountId,
            'bank_bin' => $bankBin,
            'brand_name' => $bankName,
            'account_number' => '0123456789',
            'account_holder_name' => 'SYNTHETIC HOLDER',
            'active' => '1',
            'bank_api_connected' => $apiConnected ? '1' : '0',
            'account_type' => $type,
        ];
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::response(['data' => [$record]]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => self::URL], 201),
        ]);

        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.bank_name', $bankName)
            ->assertJsonPath('data.account.last_four', '6789')
            ->assertJsonPath('data.account.qr_status', $expectedStatus);
        $this->assertSame($accountId, $connection->fresh()->account_xid);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', false);
        $this->postJson($this->adminUrl(self::PATH.'/unlink'), $this->unlinkPrecondition($connection->fresh()))->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['bank_account_xid'] === $accountId
            && $request['company_xid'] === $connection->company_xid
            && $request['purpose'] === 'UNLINK_BANK_ACCOUNT');
    }

    public static function linkedButNotQrReady(): array
    {
        return [
            'BIDV personal' => ['970418', 'BIDV', 'individual', 'virtual_account_required'],
            'OCB personal' => ['970448', 'OCB', 'individual', 'virtual_account_required'],
            'KienLongBank enterprise' => ['970452', 'KienLongBank', 'enterprise', 'virtual_account_required'],
            'MSB household' => ['970426', 'MSB', 'business_household', 'virtual_account_required'],
            'VPBank household' => ['970432', 'VPBank', 'business_household', 'virtual_account_required'],
            'VPBank unknown account type' => ['970432', 'VPBank', null, 'account_type_unverified'],
            'VietinBank enterprise' => ['970415', 'VietinBank', 'enterprise', 'account_type_unverified'],
            'Sacombank unknown account type' => ['970403', 'Sacombank', null, 'account_type_unverified'],
            'MB disconnected' => ['970422', 'MBBank', 'individual', 'bank_api_disconnected', false],
        ];
    }

    public function test_refresh_retains_link_while_bank_api_is_disconnected_then_enables_qr_when_reconnected(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $record = $this->providerAccount($connection);
        $alternative = array_replace($record, [
            'xid' => Str::uuid()->toString(),
            'bank_bin' => '970416',
            'brand_name' => 'ACB',
        ]);
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => [array_replace($record, ['bank_api_connected' => false]), $alternative]])
                ->push(['data' => [$record]])
                ->push(['data' => [array_replace($record, ['active' => false])]]),
        ]);

        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.qr_status', 'bank_api_disconnected');
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', false);
        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account.qr_status', 'ready');
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', true);
        $this->getJson($this->adminUrl(self::PATH))->assertOk()
            ->assertJsonPath('data.account', null);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', false);
    }

    public function test_unknown_bank_is_not_selected_and_malformed_bin_does_not_clear_existing_link(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = $this->connection($tenant->id);
        $record = $this->providerAccount($connection);
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'synthetic-token']),
            self::BASE_URL.'/bank-account?*' => Http::sequence()
                ->push(['data' => [array_replace($record, ['bank_bin' => 'not-a-bin'])]])
                ->push(['data' => [array_replace($record, ['bank_bin' => '970436'])]]),
        ]);
        $this->getJson($this->adminUrl(self::PATH))->assertStatus(502);
        $this->assertSame($connection->account_xid, $connection->fresh()->account_xid);
        $this->getJson($this->adminUrl(self::PATH))->assertOk()->assertJsonPath('data.account', null);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub'))->assertOk()
            ->assertJsonPath('data.available', false);
    }

    private function unlinkPrecondition(BankHubConnection $connection): array
    {
        return ['expected_account_key' => app(BankHubService::class)->accountKey($connection, $connection->account_xid)];
    }

    private function connection(string $tenantId, string $accountNumber = '0123456789'): BankHubConnection
    {
        return BankHubConnection::create([
            'tenant_id' => $tenantId,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'qr_status' => 'ready',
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
