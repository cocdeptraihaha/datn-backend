<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Services\Orders\PaymentNoticeService;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class PaymentNoticeAndReportContractTest extends TenantApiTestCase
{
    use CreatesOrderFixtures;

    public function test_cod_remittance_hooks_paid_notice_once_for_customer_and_shop(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $customer = Customer::create(['name' => 'Khách', 'phone' => '0900000001']);
        $order = $this->makeOrder('ORD-NOTICE-1', [
            'customer_id' => $customer->id,
            'payment_method' => 'cod',
            'grand_total' => '199000.00',
        ]);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [
            'reference' => 'COURIER-1',
        ])->assertOk();

        // Collection is evidence only; no "paid" notice yet.
        $this->assertSame(0, PaymentNotice::count());

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), [
            'reference' => 'BANK-1',
        ])->assertOk();

        $this->assertSame(2, PaymentNotice::count());
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'recipient_type' => 'shop',
            'event' => 'paid',
            'reference' => 'BANK-1',
            'amount_dong' => 199000,
        ]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'recipient_type' => 'customer',
            'customer_id' => $customer->id,
            'event' => 'paid',
            'amount_dong' => 199000,
        ]);

        app(PaymentNoticeService::class)->notify($order->fresh(), 'paid', 'BANK-1');
        app(PaymentNoticeService::class)->notify($order->fresh(), 'paid', 'BANK-2');
        $this->assertSame(2, PaymentNotice::count());

        $admin = $this->getJson($this->adminUrl('admin/payment-notices'))->assertOk();
        $admin->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.recipient_type', 'shop')
            ->assertJsonPath('data.0.event', 'paid')
            ->assertJsonPath('data.0.amount_dong', 199000)
            ->assertJsonPath('data.0.reference', 'BANK-1')
            ->assertJsonPath('data.0.order_number', 'ORD-NOTICE-1');

        $token = $this->customerToken($tenant, $customer);
        $customerList = $this->withBearer($token)
            ->getJson($this->tenantUrl($this->domainOf($tenant), 'customer/payment-notices'))
            ->assertOk();
        $customerList->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event', 'paid')
            ->assertJsonPath('data.0.amount_dong', 199000)
            ->assertJsonPath('data.0.order_number', 'ORD-NOTICE-1');
        $this->assertSame(['customer'], array_column($customerList->json('data'), 'recipient_type'));
    }

    public function test_customer_notice_list_is_owned_and_shop_list_stays_tenant_scoped(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $mine = Customer::create(['name' => 'Tôi', 'phone' => '0900000002']);
        $other = Customer::create(['name' => 'Khác', 'phone' => '0900000003']);

        $myOrder = $this->makeOrder('ORD-MINE-1', ['customer_id' => $mine->id]);
        $otherOrder = $this->makeOrder('ORD-OTHER-1', ['customer_id' => $other->id]);

        $notices = app(PaymentNoticeService::class);
        $notices->notify($myOrder, 'paid', 'REF-MINE');
        $notices->notify($otherOrder, 'paid', 'REF-OTHER');

        $this->getJson($this->adminUrl('admin/payment-notices'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $token = $this->customerToken($tenant, $mine);
        $response = $this->withBearer($token)
            ->getJson($this->tenantUrl($this->domainOf($tenant), 'customer/payment-notices'))
            ->assertOk();

        $response->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order_number', 'ORD-MINE-1');
        $this->assertStringNotContainsString('ORD-OTHER-1', $response->getContent());
    }

    public function test_each_confirmed_partial_refund_gets_its_own_notice_and_retry_is_deduped(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $customer = Customer::create(['name' => 'Hoàn', 'phone' => '0900000004']);
        $order = $this->makeOrder('ORD-REFUND-1', [
            'customer_id' => $customer->id,
            'grand_total' => '200000.00',
            'financial_status' => 'paid',
        ]);

        OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 40000,
            'reason' => 'pending should not count',
            'status' => 'pending',
        ]);
        $first = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 50000,
            'reason' => 'first partial refund',
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'reference' => 'RF-1',
        ]);
        $second = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 30000,
            'reason' => 'second partial refund',
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'reference' => 'RF-2',
        ]);

        $service = app(PaymentNoticeService::class);
        $service->notify($order, 'refunded', (string) $first->id);
        $service->notify($order, 'refunded', (string) $first->id);
        $service->notify($order, 'refunded', (string) $second->id);
        $service->notify($order, 'paid', 'PAY-1');

        $this->assertSame(4, PaymentNotice::where('event', 'refunded')->count());
        $this->assertSame(2, PaymentNotice::where('event', 'paid')->count());
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'recipient_type' => 'customer',
            'event' => 'refunded',
            'amount_dong' => 50000,
            'reference' => (string) $first->id,
        ]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'recipient_type' => 'shop',
            'event' => 'refunded',
            'amount_dong' => 30000,
            'reference' => (string) $second->id,
        ]);
        $this->assertDatabaseMissing('payment_notices', [
            'order_id' => $order->id,
            'event' => 'refunded',
            'amount_dong' => 80000,
        ]);

        $admin = $this->getJson($this->adminUrl('admin/payment-notices?event=refunded'))->assertOk();
        $admin->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.event', 'refunded')
            ->assertJsonPath('data.0.amount_dong', 30000)
            ->assertJsonPath('data.0.reference', (string) $second->id);
        $this->assertEqualsCanonicalizing(
            [30000, 50000],
            array_column($admin->json('data'), 'amount_dong'),
        );
    }

    public function test_payment_report_separates_real_refunded_awaiting_cod_and_sandbox(): void
    {
        $this->actingAsTenantRole('owner');
        $now = now();

        $codRemitted = $this->makeOrder('ORD-REP-COD', [
            'payment_method' => 'cod',
            'financial_status' => 'paid',
            'grand_total' => '100000.00',
            'cod_remitted_at' => $now,
            'cod_remitted_dong' => 100000,
            'cod_remittance_reference' => '=1+1',
        ]);
        $awaiting = $this->makeOrder('ORD-REP-WAIT', [
            'payment_method' => 'cod',
            'financial_status' => 'pending',
            'grand_total' => '150000.00',
            'cod_collected_at' => $now,
            'cod_collected_dong' => 150000,
            'cod_collection_reference' => 'COURIER-WAIT',
        ]);
        $banking = $this->makeOrder('ORD-REP-BANK', [
            'payment_method' => 'banking',
            'financial_status' => 'paid',
            'grand_total' => '200000.00',
        ]);
        $sandbox = $this->makeOrder('ORD-REP-SAND', [
            'payment_method' => 'banking',
            'financial_status' => 'paid',
            'grand_total' => '300000.00',
        ]);
        $refunded = $this->makeOrder('ORD-REP-REF', [
            'payment_method' => 'cod',
            'financial_status' => 'paid',
            'grand_total' => '90000.00',
        ]);

        PaymentEvent::create([
            'order_id' => $banking->id,
            'event_type' => PaymentEvent::BANK_IPN_MATCHED,
            'actor_type' => 'system',
            'amount_dong' => 200000,
            'is_sandbox' => false,
            'evidence_reference' => 'IPN-REAL',
            'occurred_at' => $now,
        ]);
        PaymentEvent::create([
            'order_id' => $sandbox->id,
            'event_type' => PaymentEvent::BANK_IPN_MATCHED,
            'actor_type' => 'system',
            'amount_dong' => 300000,
            'is_sandbox' => true,
            'evidence_reference' => 'IPN-SIM',
            'occurred_at' => $now,
        ]);

        OrderRefund::create([
            'order_id' => $refunded->id,
            'amount_dong' => 30000,
            'reason' => 'pending',
            'status' => 'pending',
            'is_sandbox' => false,
        ]);
        OrderRefund::create([
            'order_id' => $refunded->id,
            'amount_dong' => 50000,
            'reason' => 'confirmed refund',
            'status' => 'confirmed',
            'is_sandbox' => false,
            'confirmed_at' => $now,
            'reference' => 'RF-REAL',
        ]);
        OrderRefund::create([
            'order_id' => $sandbox->id,
            'amount_dong' => 20000,
            'reason' => 'sandbox refund',
            'status' => 'confirmed',
            'is_sandbox' => true,
            'confirmed_at' => $now,
            'reference' => 'RF-SIM',
        ]);

        $response = $this->getJson($this->adminUrl('admin/payment-report'))->assertOk();

        $response->assertJsonPath('data.summary.real_receipt_dong', 300000)
            ->assertJsonPath('data.summary.cod_remitted_dong', 100000)
            ->assertJsonPath('data.summary.bank_received_dong', 200000)
            ->assertJsonPath('data.summary.refunded_dong', 50000)
            ->assertJsonPath('data.summary.awaiting_cod_dong', 150000)
            ->assertJsonPath('data.summary.sandbox_received_dong', 300000)
            ->assertJsonPath('data.summary.sandbox_refunded_dong', 20000)
            ->assertJsonPath('data.summary.sandbox_excluded_from_real', true)
            ->assertJsonPath('data.summary.counts.real_receipt', 2)
            ->assertJsonPath('data.summary.counts.refunded', 1)
            ->assertJsonPath('data.summary.counts.awaiting_cod', 1)
            ->assertJsonPath('data.summary.counts.sandbox_received', 1)
            ->assertJsonPath('data.summary.counts.sandbox_refunded', 1);

        $sources = array_column($response->json('data.rows'), 'source');
        sort($sources);
        $this->assertSame(
            ['bank_ipn', 'cod_collection', 'cod_remittance', 'order_refund', 'sandbox_ipn', 'sandbox_refund'],
            $sources,
        );

        $minimum = $this->getJson($this->adminUrl('admin/payment-report?method=banking'))->assertOk();
        $minimum->assertJsonPath('data.filters.method', 'banking')
            ->assertJsonPath('data.summary.real_receipt_dong', 200000)
            ->assertJsonPath('data.summary.cod_remitted_dong', 0)
            ->assertJsonPath('data.summary.refunded_dong', 0)
            ->assertJsonPath('data.summary.awaiting_cod_dong', 0)
            ->assertJsonPath('data.summary.sandbox_received_dong', 300000)
            ->assertJsonPath('data.summary.sandbox_refunded_dong', 20000);

        $pending = $this->getJson($this->adminUrl('admin/payment-report?status=pending'))->assertOk();
        $pending->assertJsonPath('data.summary.awaiting_cod_dong', 150000)
            ->assertJsonPath('data.summary.real_receipt_dong', 0)
            ->assertJsonPath('data.rows.0.order_number', 'ORD-REP-WAIT');

        $refundedOnly = $this->getJson($this->adminUrl('admin/payment-report?status=refunded'))->assertOk();
        $refundedOnly->assertJsonPath('data.filters.status', 'refunded')
            ->assertJsonPath('data.summary.real_receipt_dong', 0)
            ->assertJsonPath('data.summary.awaiting_cod_dong', 0)
            ->assertJsonPath('data.summary.refunded_dong', 50000)
            ->assertJsonPath('data.summary.sandbox_refunded_dong', 20000)
            ->assertJsonPath('data.summary.counts.refunded', 1)
            ->assertJsonPath('data.summary.counts.sandbox_refunded', 1);
        $refundSources = array_column($refundedOnly->json('data.rows'), 'source');
        sort($refundSources);
        $this->assertSame(['order_refund', 'sandbox_refund'], $refundSources);
        $this->assertEquals(
            ['paid'],
            array_values(array_unique(array_column($refundedOnly->json('data.rows'), 'financial_status'))),
        );

        $outsideWindow = $this->getJson($this->adminUrl('admin/payment-report?from=2099-01-01&to=2099-12-31'))->assertOk();
        $outsideWindow->assertJsonPath('data.summary.real_receipt_dong', 0)
            ->assertJsonPath('data.rows', []);

        $this->getJson($this->adminUrl('admin/payment-report?from=2026-12-20&to=2026-12-19'))
            ->assertStatus(422);

        $csv = $this->getJson($this->adminUrl('admin/payment-report/export'))->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $csv->headers->get('Content-Disposition'));

        $content = $csv->getContent();
        $this->assertStringContainsString('category,source,occurred_at,order_number,payment_method,financial_status,amount_dong,reference', $content);
        $this->assertStringContainsString("'=1+1", $content);
        $this->assertStringNotContainsString("\n=1+1", $content);

        $codCsv = $this->getJson($this->adminUrl('admin/payment-report/export?method=cod'))->assertOk()->getContent();
        $this->assertStringContainsString('ORD-REP-COD', $codCsv);
        $this->assertStringNotContainsString('ORD-REP-BANK', $codCsv);
    }

    public function test_payment_report_date_filters_use_vietnam_local_day_bounds(): void
    {
        $this->actingAsTenantRole('owner');

        $timestamps = [
            'BEFORE' => '2026-12-21 16:59:59',
            'START' => '2026-12-21 17:00:00',
            'INSIDE' => '2026-12-22 16:59:59',
            'NEXT' => '2026-12-22 17:00:00',
        ];

        foreach ($timestamps as $suffix => $timestamp) {
            $this->makeOrder('ORD-TZ-'.$suffix, [
                'payment_method' => 'cod',
                'financial_status' => 'paid',
                'grand_total' => '50000.00',
                'cod_remitted_at' => Carbon::parse($timestamp, 'UTC'),
                'cod_remitted_dong' => 50000,
                'cod_remittance_reference' => 'REF-'.$suffix,
            ]);
        }

        $day = $this->getJson($this->adminUrl('admin/payment-report?from=2026-12-22&to=2026-12-22'))
            ->assertOk()
            ->assertJsonPath('data.filters.from', '2026-12-22')
            ->assertJsonPath('data.filters.to', '2026-12-22');
        $this->assertEqualsCanonicalizing(
            ['ORD-TZ-START', 'ORD-TZ-INSIDE'],
            array_column($day->json('data.rows'), 'order_number'),
        );

        $fromOnly = $this->getJson($this->adminUrl('admin/payment-report?from=2026-12-22'))->assertOk();
        $this->assertEqualsCanonicalizing(
            ['ORD-TZ-START', 'ORD-TZ-INSIDE', 'ORD-TZ-NEXT'],
            array_column($fromOnly->json('data.rows'), 'order_number'),
        );

        $toOnly = $this->getJson($this->adminUrl('admin/payment-report?to=2026-12-22'))->assertOk();
        $this->assertEqualsCanonicalizing(
            ['ORD-TZ-BEFORE', 'ORD-TZ-START', 'ORD-TZ-INSIDE'],
            array_column($toOnly->json('data.rows'), 'order_number'),
        );

        $empty = $this->getJson($this->adminUrl('admin/payment-report'))->assertOk();
        $empty->assertJsonPath('data.filters.from', null)
            ->assertJsonPath('data.filters.to', null);
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $suffix): string => 'ORD-TZ-'.$suffix, array_keys($timestamps)),
            array_column($empty->json('data.rows'), 'order_number'),
        );

        $csv = $this->getJson($this->adminUrl('admin/payment-report/export?from=2026-12-22&to=2026-12-22'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('ORD-TZ-START', $csv);
        $this->assertStringContainsString('ORD-TZ-INSIDE', $csv);
        $this->assertStringNotContainsString('ORD-TZ-BEFORE', $csv);
        $this->assertStringNotContainsString('ORD-TZ-NEXT', $csv);
    }

    private function customerToken($tenant, Customer $customer): string
    {
        $account = CustomerAccount::create([
            'name' => $customer->name,
            'email' => 'notice-'.uniqid().'@example.test',
            'password' => 'secret-password',
        ]);
        $customer->update(['customer_account_id' => $account->id]);

        $this->app['auth']->forgetGuards();

        return $account->createToken('customer-session:'.$tenant->id, [
            'customer',
            'tenant:'.$tenant->id,
        ])->plainTextToken;
    }

    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function domainOf($tenant): string
    {
        return (string) $tenant->domains()->value('domain');
    }
}
