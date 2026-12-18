<?php

namespace Tests\Feature;

use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class CheckBankHubDeliveryCommandTest extends TenantApiTestCase
{
    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'simulation_enabled' => false,
            'client_id' => 'sandbox-client-id',
            'client_secret' => 'sandbox-client-secret',
            'ipn_key' => 'sandbox-ipn-key',
        ]]);
    }

    public function test_reports_a_provider_deposit_for_a_pending_order_without_leaking_or_marking_paid(): void
    {
        $tenant = $this->makeTenant('shop-one', 'shop-one.localhost');
        $payment = $this->makePayment('ORD-CHECK-1', 'BH1X0123456789ABCDEF');
        $order = $payment->order;
        $this->fakeProvider([$this->row($payment, [
            'transaction_id' => 'txn-secret-1',
            'transaction_content' => 'Thanh toan '.$payment->transfer_code,
        ])]);

        $code = Artisan::call('payments:check-bankhub', [
            'tenant' => 'shop-one.localhost',
            'order' => 'ORD-CHECK-1',
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        foreach ([
            'local_paid=no',
            'match_count=1',
            'exact_match_count=1',
            'duplicate_deposits=no',
            'account_mismatch=no',
            'amount_mismatch=no',
            'webhook_success=yes',
            'potential_missed_ipn=yes',
        ] as $line) {
            $this->assertStringContainsString($line, $output);
        }
        foreach ([
            $payment->transfer_code,
            $payment->account_number,
            $payment->account_xid,
            'txn-secret-1',
            'Thanh toan',
            'sandbox-token',
            'sandbox-client-secret',
            'ORD-CHECK-1',
        ] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('bank_hub_payments', [
            'order_id' => $order->id,
            'transaction_id' => null,
            'paid_at' => null,
        ]);
        Http::assertSent(function (Request $request) use ($payment): bool {
            if ($request->method() !== 'GET' || ! str_starts_with($request->url(), self::BASE_URL.'/transaction?')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['q'] ?? null) === $payment->transfer_code
                && ($query['bank_account_xid'] ?? null) === $payment->account_xid
                && ($query['transfer_type'] ?? null) === 'credit';
        });
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/token'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization'));
    }

    public function test_resolves_tenant_by_slug_or_id_and_scopes_the_order_lookup(): void
    {
        $tenant = $this->makeTenant('pool-abcd', 'mystore.localhost');
        $payment = $this->makePayment('ORD-SHARED', 'BH2X0123456789ABCDEF');
        $other = $this->makeTenant('other-shop', 'other-shop.localhost');
        $this->fakeProvider([$this->row($payment, ['transaction_content' => $payment->transfer_code])]);

        $this->assertSame(1, Artisan::call('payments:check-bankhub', ['tenant' => 'mystore', 'order' => 'ORD-SHARED']));
        $this->assertStringContainsString('match_count=1', Artisan::output());

        $this->assertSame(1, Artisan::call('payments:check-bankhub', ['tenant' => $tenant->id, 'order' => 'ORD-SHARED']));
        $this->assertStringContainsString('match_count=1', Artisan::output());

        $this->assertSame(1, Artisan::call('payments:check-bankhub', ['tenant' => $other->id, 'order' => 'ORD-MISSING']));
        $this->assertStringContainsString('Order not found.', Artisan::output());

        $this->assertSame(1, Artisan::call('payments:check-bankhub', ['tenant' => 'no-such-shop', 'order' => 'ORD-SHARED']));
        $this->assertStringContainsString('Tenant not found.', Artisan::output());
        Http::assertSentCount(4);
    }

    public function test_requires_exact_token_account_snapshot_integer_amount_and_flags_mismatch(): void
    {
        $this->makeTenant('shop-two', 'shop-two.localhost');
        $payment = $this->makePayment('ORD-CHECK-2', 'BH3X0123456789ABCDEF');
        $this->fakeProvider([
            $this->row($payment, [
                'transaction_content' => 'Thanh toan XX'.$payment->transfer_code.'YY',
                'payment_code' => $payment->transfer_code.'Z',
            ]),
            $this->row($payment, ['account_number' => '9999999999']),
            $this->row($payment, ['bank_account_xid' => Str::uuid()->toString()]),
            $this->row($payment, ['transfer_type' => 'debit']),
            $this->row($payment, ['amount' => 240000.5]),
            $this->row($payment, ['amount' => 239999, 'webhook_success' => 0]),
        ]);

        $code = Artisan::call('payments:check-bankhub', [
            'tenant' => 'shop-two',
            'order' => 'ORD-CHECK-2',
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('local_paid=no', $output);
        $this->assertStringContainsString('match_count=1', $output);
        $this->assertStringContainsString('exact_match_count=0', $output);
        $this->assertStringContainsString('account_mismatch=yes', $output);
        $this->assertStringContainsString('amount_mismatch=yes', $output);
        $this->assertStringContainsString('webhook_success=no', $output);
        $this->assertStringContainsString('potential_missed_ipn=no', $output);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
    }

    public function test_flags_duplicate_deposits_for_the_same_transfer_code(): void
    {
        $this->makeTenant('shop-three', 'shop-three.localhost');
        $payment = $this->makePayment('ORD-CHECK-3', 'BH4X0123456789ABCDEF');
        $this->fakeProvider([
            $this->row($payment, ['transaction_id' => 'txn-dup-1', 'webhook_success' => 0]),
            $this->row($payment, ['transaction_id' => 'txn-dup-2', 'webhook_success' => 1]),
        ]);

        $code = Artisan::call('payments:check-bankhub', [
            'tenant' => 'shop-three',
            'order' => 'ORD-CHECK-3',
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('match_count=2', $output);
        $this->assertStringContainsString('exact_match_count=2', $output);
        $this->assertStringContainsString('duplicate_deposits=yes', $output);
        $this->assertStringContainsString('webhook_success=yes', $output);
        $this->assertStringContainsString('potential_missed_ipn=yes', $output);
    }

    public function test_local_paid_order_is_clean_and_unauthorized_response_refreshes_token_once(): void
    {
        $this->makeTenant('shop-four', 'shop-four.localhost');
        $payment = $this->makePayment('ORD-CHECK-4', 'BH5X0123456789ABCDEF');
        $payment->order->update(['financial_status' => 'paid']);
        $payment->update(['transaction_id' => 'local-txn-4', 'paid_at' => now()]);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::sequence()
                ->push(['access_token' => 'first-token'], 201)
                ->push(['access_token' => 'second-token'], 201),
            self::BASE_URL.'/transaction?*' => Http::sequence()
                ->push(['message' => 'expired'], 401)
                ->push(['data' => [$this->row($payment)]], 200),
        ]);

        $code = Artisan::call('payments:check-bankhub', [
            'tenant' => 'shop-four',
            'order' => 'ORD-CHECK-4',
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('local_paid=yes', $output);
        $this->assertStringContainsString('match_count=1', $output);
        $this->assertStringContainsString('potential_missed_ipn=no', $output);
        $this->assertStringContainsString('duplicate_deposits=no', $output);
        $this->assertStringContainsString('amount_mismatch=no', $output);
        $this->assertStringContainsString('account_mismatch=no', $output);

        $tokenRequests = collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/token');
        $this->assertCount(2, $tokenRequests);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::BASE_URL.'/transaction?')
            && $request->hasHeader('Authorization', 'Bearer second-token'));
        Http::assertSentCount(4);
    }

    private function makeTenant(string $id, string $domain): Tenant
    {
        $tenant = Event::fakeFor(fn () => Tenant::query()->create(['id' => $id]));
        $tenant->domains()->create(['domain' => $domain]);

        return $tenant;
    }

    private function makePayment(string $orderNumber, string $transferCode): BankHubPayment
    {
        $order = Order::query()->create([
            'order_number' => $orderNumber,
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ]);

        return $order->bankHubPayment()->create([
            'transfer_code' => $transferCode,
            'token_hash' => hash('sha256', Str::random(48)),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'amount_vnd' => 240000,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function fakeProvider(array $rows): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction?*' => Http::response(['data' => $rows], 200),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function row(BankHubPayment $payment, array $overrides = []): array
    {
        return array_replace([
            'transaction_id' => 'txn-1',
            'bank_account_xid' => $payment->account_xid,
            'account_number' => $payment->account_number,
            'transfer_type' => 'credit',
            'amount' => $payment->amount_vnd,
            'transaction_content' => 'Thanh toan '.$payment->transfer_code,
            'payment_code' => $payment->transfer_code,
            'webhook_success' => 1,
        ], $overrides);
    }
}
