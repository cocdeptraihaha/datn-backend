<?php

namespace Tests\Feature\Contract;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Models\PaymentNotification;
use App\Models\UserTenant;
use App\Services\Orders\PaymentNoticeService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class PaymentNoticeBankLinkContractTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'client_id' => 'fixture-client',
            'client_secret' => 'fixture-only-secret',
            'ipn_key' => 'fixture-only-ipn',
        ]]);
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_orders_view_staff_receives_redacted_link_flag_without_provider_or_history_changes(): void
    {
        [$tenant, $user] = $this->actingAsTenantRole('staff');
        UserTenant::where('tenant_id', $tenant->id)->where('user_id', $user->id)
            ->firstOrFail()->update(['permissions' => ['orders.view']]);
        $order = Order::create([
            'order_number' => 'ORD-NOTICE-FLAG',
            'customer_name' => 'Fixture',
            'customer_phone' => '0900000009',
            'grand_total' => 240000,
            'shipping_address' => ['address' => 'Fixture'],
        ]);
        app(PaymentNoticeService::class)->notify($order, PaymentNotice::EVENT_PAID, 'fixture-ref');

        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970418',
            'bank_name' => 'BIDV',
            'account_number' => '0000001234',
            'account_holder' => 'SYNTHETIC HOLDER',
            'accounts_checked_at' => now(),
            'qr_status' => 'virtual_account_required',
        ]);

        $url = $this->adminUrl('admin/payment-notices');
        $this->getJson($url)->assertOk()
            ->assertJsonPath('meta.bank_hub_linked', true)
            ->assertJsonPath('data.0.order_number', $order->order_number)
            ->assertJsonPath('data.0.amount_dong', 240000)
            ->assertJsonMissingPath('meta.account')
            ->assertDontSee('SYNTHETIC HOLDER')
            ->assertDontSee('0000001234')
            ->assertDontSee($connection->account_xid);
        $this->getJson($this->adminUrl('admin/payments/sepay-bank-hub'))->assertForbidden();

        $connection->update(['qr_status' => 'bank_api_disconnected']);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.bank_hub_linked', true);

        $connection->update(['account_xid' => null, 'qr_status' => 'not_linked']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('meta.bank_hub_linked', false)
            ->assertJsonPath('data.0.order_number', $order->order_number);
        $this->assertDatabaseCount('payment_notices', 1);
        Http::assertNothingSent();
    }

    public function test_confirmed_ipn_memo_is_exact_redacted_and_immutable_on_duplicate(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0000001234',
            'account_holder' => 'FIXTURE HOLDER',
            'accounts_checked_at' => now(),
            'qr_status' => 'ready',
        ]);
        $payment = $this->payment($connection, 'ORD-IPN-MEMO');
        $memo = 'Thanh toán nội dung thực tế '.$payment->transfer_code;
        $ipn = [
            'transfer_type' => 'credit',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'amount' => 240000,
            'transaction_id' => 'IPN-MEMO-TX',
            'content' => $memo,
        ];
        $this->postIpn($ipn);
        $this->postIpn(array_replace($ipn, ['content' => $payment->transfer_code.' different replay memo']));
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->assertDatabaseCount('payment_events', 1);
        $this->assertSame($memo, PaymentEvent::query()->sole()->meta['payment_content']);
        $this->assertSame(['amount_valid' => true], PaymentNotification::query()->sole()->payload);
        $this->getJson($this->adminUrl('admin/payment-notices?order_id='.$payment->order_id))
            ->assertOk()
            ->assertJsonPath('data.0.payment_content', $memo)
            ->assertDontSee('different replay memo');

        // A confirmed transfer may have a structured payment code but no
        // actual memo. Do not substitute the requested QR transfer code.
        $missing = $this->payment($connection, 'ORD-IPN-NO-MEMO');
        $this->postIpn(array_replace($ipn, [
            'transaction_id' => 'IPN-NO-MEMO-TX',
            'payment_code' => $missing->transfer_code,
            'content' => null,
        ]));
        $this->assertDatabaseHas('orders', ['id' => $missing->order_id, 'financial_status' => 'paid']);
        $this->getJson($this->adminUrl('admin/payment-notices?order_id='.$missing->order_id))
            ->assertOk()->assertJsonPath('data.0.payment_content', null);

        $withIdentifier = $this->payment($connection, 'ORD-IPN-REDACT');
        $redactedIpn = array_replace($ipn, [
            'transaction_id' => 'IPN-REDACT-TX',
            'content' => $withIdentifier->transfer_code.' '.$connection->account_number.' '.$connection->account_xid.' Authorization: Bearer fixture-private-token',
        ]);
        $this->postIpn($redactedIpn);
        $expectedRedacted = $withIdentifier->transfer_code.' [đã ẩn] [đã ẩn] [đã ẩn]';
        $this->getJson($this->adminUrl('admin/payment-notices?order_id='.$withIdentifier->order_id))
            ->assertOk()->assertJsonPath('data.0.payment_content', $expectedRedacted)
            ->assertDontSee($connection->account_number)->assertDontSee($connection->account_xid)
            ->assertDontSee('fixture-private-token');

        $foreign = Event::fakeFor(fn () => TenantFactory::new()->create());
        $this->withHeader('X-Tenant-Id', $foreign->id)
            ->getJson($this->adminUrl('admin/payment-notices?order_id='.$payment->order_id))
            ->assertForbidden()->assertDontSee($memo);
        Http::assertNothingSent();
    }

    public function test_memo_is_not_borrowed_from_other_orders_or_wrong_events_amounts_references_and_refunds(): void
    {
        $this->actingAsTenantRole();
        $one = $this->order('ORD-OTHER-EVENT');
        $two = $this->order('ORD-NOTICE');
        $service = app(PaymentNoticeService::class);
        $service->notify($two, PaymentNotice::EVENT_PAID, 'TX-EXACT');
        $event = [
            'order_id' => $two->id,
            'event_type' => PaymentEvent::BANK_IPN_MATCHED,
            'actor_type' => 'system',
            'amount_dong' => 240000,
            'evidence_type' => 'bank_ipn',
            'evidence_reference' => 'TX-EXACT',
            'meta' => ['payment_content' => 'DO NOT DISPLAY'],
            'occurred_at' => now(),
        ];
        foreach ([
            ['order_id' => $one->id],
            ['event_type' => PaymentEvent::MERCHANT_REMITTED],
            ['evidence_reference' => 'TX-DIFFERENT'],
            ['amount_dong' => 239999],
            ['evidence_type' => 'manual'],
            ['actor_type' => 'merchant'],
        ] as $wrong) {
            PaymentEvent::create(array_replace($event, $wrong));
        }
        $url = $this->adminUrl('admin/payment-notices?order_id='.$two->id.'&event=paid');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.payment_content', null)->assertDontSee('DO NOT DISPLAY');

        // An old bank event has only the expected transfer code, not a memo.
        PaymentEvent::create(array_replace($event, ['meta' => ['transfer_code' => 'EXPECTED-ONLY']]));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.payment_content', null)->assertDontSee('EXPECTED-ONLY');

        // Two otherwise matching events are ambiguous and must not supply one
        // arbitrarily. A refund sharing that reference must not expose it.
        PaymentEvent::create(array_replace($event, ['meta' => ['payment_content' => 'AMBIGUOUS']]));
        PaymentNotice::create([
            'order_id' => $two->id,
            'order_number' => $two->order_number,
            'recipient_type' => PaymentNotice::RECIPIENT_SHOP,
            'event' => PaymentNotice::EVENT_REFUNDED,
            'reference' => 'TX-EXACT',
            'amount_dong' => 240000,
            'title' => 'Fixture refund',
            'message' => 'Fixture refund message',
            'dedupe_key' => 'fixture-refund-memo',
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.payment_content', null)->assertDontSee('AMBIGUOUS');
        $this->getJson($this->adminUrl('admin/payment-notices?order_id='.$two->id.'&event=refunded'))
            ->assertOk()->assertJsonPath('data.0.payment_content', null)->assertDontSee('AMBIGUOUS');
    }

    private function order(string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Fixture',
            'customer_phone' => '0900000009',
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
            'shipping_address' => ['address' => 'Fixture'],
        ]);
    }

    private function payment(BankHubConnection $connection, string $number): BankHubPayment
    {
        return $this->order($number)->bankHubPayment()->create([
            'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $number), 0, 16)),
            'token_hash' => hash('sha256', $number),
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
            'amount_vnd' => 240000,
        ]);
    }

    private function postIpn(array $transaction): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $transaction, [
            'Authorization' => 'Apikey fixture-only-ipn',
        ])->assertOk()->assertExactJson(['success' => true]);
    }

    public function test_flag_is_tenant_scoped_and_requires_persisted_verification_and_enabled_integration(): void
    {
        [$tenantA, $user] = $this->actingAsTenantRole('staff');
        UserTenant::where('tenant_id', $tenantA->id)->where('user_id', $user->id)
            ->firstOrFail()->update(['permissions' => ['orders.view']]);
        $tenantB = Event::fakeFor(fn () => TenantFactory::new()->create());
        UserTenant::create([
            'tenant_id' => $tenantB->id,
            'user_id' => $user->id,
            'role' => 'staff',
            'permissions' => ['orders.view'],
        ]);
        $connection = BankHubConnection::create([
            'tenant_id' => $tenantA->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'qr_status' => 'ready',
            'accounts_checked_at' => null,
        ]);

        $url = $this->adminUrl('admin/payment-notices');
        $this->getJson($url)->assertOk()->assertJsonPath('meta.bank_hub_linked', false);
        $connection->update(['accounts_checked_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.bank_hub_linked', true);
        $this->withHeader('X-Tenant-Id', $tenantB->id)
            ->getJson($url)->assertOk()->assertJsonPath('meta.bank_hub_linked', false);
        config(['services.sepay_bank_hub.enabled' => false]);
        $this->withHeader('X-Tenant-Id', $tenantA->id)
            ->getJson($url)->assertOk()->assertJsonPath('meta.bank_hub_linked', false);
        Http::assertNothingSent();
    }
}
