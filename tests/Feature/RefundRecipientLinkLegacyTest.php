<?php

namespace Tests\Feature;

use App\Mail\OrderRefundMail;
use App\Models\AfterSaleRequest;
use App\Models\AfterSaleRequestEvent;
use App\Models\Order;
use App\Models\OrderRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class RefundRecipientLinkLegacyTest extends TenantApiTestCase
{
    /**
     * Simulate a pre-existing approved after-sale case: old checkout records
     * may not have a contact snapshot even when an authenticated buyer exists.
     */
    private function fixture(string $accountEmail): array
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole();
        [$account, $customer] = $this->createCustomerAccountFixture($accountEmail);
        $order = Order::create([
            'order_number' => 'ORD-LEGACY-'.Str::upper(Str::random(6)),
            'customer_id' => $customer->id,
            'customer_name' => 'Test Customer',
            'customer_phone' => '0900000001',
            'customer_email' => null,
            'status' => 'completed',
            'financial_status' => 'paid',
            'fulfillment_status' => 'delivered',
            'payment_method' => 'cod',
            'subtotal' => 100000,
            'grand_total' => 100000,
            'shipping_address' => ['street' => 'Test street'],
            'delivered_at' => now()->subDay(),
            'cod_collected_dong' => 100000,
            'cod_remitted_dong' => 100000,
        ]);
        $case = AfterSaleRequest::create([
            'request_number' => 'YC-LEGACY-'.Str::upper(Str::random(6)),
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'type' => AfterSaleRequest::TYPE_RETURN_REFUND,
            'status' => AfterSaleRequest::STATUS_WAITING_REFUND,
            'reason_code' => 'defective',
            'requested_amount_dong' => 100000,
            'approved_amount_dong' => 100000,
            'idempotency_key' => Str::uuid()->toString(),
        ]);
        $voucher = OrderRefund::create([
            'order_id' => $order->id,
            'after_sale_request_id' => $case->id,
            'amount_dong' => 100000,
            'reason' => 'Legacy case fixture',
            'status' => OrderRefund::APPROVED,
            'is_sandbox' => true,
            'requested_by' => $owner->id,
            'approved_by' => $owner->id,
        ]);
        $case->update(['refund_id' => $voucher->id]);

        return [$tenant, $domain, $account, $order, $case, $voucher];
    }

    public function test_legacy_order_missing_snapshot_uses_linked_account_and_same_shop(): void
    {
        [, $domain, $account, $order, $case, $voucher] = $this->fixture('linked-refund-buyer@example.test');
        $this->getJson($this->adminUrl('admin/refunds'))->assertOk()->assertJsonPath('data.0.can_resend_recipient_link', true);
        $this->postJson($this->adminUrl("admin/refunds/{$voucher->id}/recipient-link"), [
            'recipient' => 'arbitrary@example.test',
        ])->assertAccepted();

        Mail::assertQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo($account->email)
            && $mail->orderNumber === $order->order_number
            && parse_url((string) $mail->orderUrl, PHP_URL_HOST) === $domain);
        Mail::assertNotQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo('arbitrary@example.test'));
        $this->assertNull($case->fresh()->bank_account_number);
        $this->assertSame(OrderRefund::APPROVED, $voucher->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_no_trusted_email_never_guesses_a_destination_and_keeps_authenticated_fallback(): void
    {
        [$tenant, $domain, $account, $order, $case, $voucher] = $this->fixture('legacy-unusable-address');
        $this->postJson($this->adminUrl("admin/refunds/{$voucher->id}/recipient-link"))
            ->assertUnprocessable();
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->assertNull($voucher->fresh()->recipient_link_hash);
        $this->postJson($this->adminUrl("admin/after-sales/{$case->id}/refund/start"))
            ->assertUnprocessable()->assertJsonPath('code', 'bank_account_missing');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $token = $account->createToken('legacy-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $this->patchJson($this->tenantUrl($domain, "customer/after-sales/{$case->id}/bank-account"), [
            'bank_name' => 'Test Bank',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TEST BUYER',
            'confirmed' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('data.bank_account.masked_account_number', '****7890');
        $this->assertSame(AfterSaleRequest::STATUS_WAITING_REFUND, $case->fresh()->status);
        $this->assertSame(OrderRefund::APPROVED, $voucher->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        Http::assertNothingSent();
    }

    public function test_after_sale_bank_update_rolls_back_if_token_consumption_fails_then_retry_succeeds(): void
    {
        [, $domain, , $order, $case, $voucher] = $this->fixture('atomic-refund-buyer@example.test');
        $this->postJson($this->adminUrl("admin/refunds/{$voucher->id}/recipient-link"))->assertAccepted();
        $mail = Mail::queued(OrderRefundMail::class)->sole();
        parse_str((string) parse_url((string) $mail->orderUrl, PHP_URL_FRAGMENT), $fragment);
        $digest = $voucher->fresh()->recipient_link_hash;
        $failedOnce = false;
        OrderRefund::updated(function (OrderRefund $row) use ($voucher, &$failedOnce): void {
            if (! $failedOnce && $row->id === $voucher->id && $row->wasChanged('recipient_link_hash') && $row->recipient_link_hash === null) {
                $failedOnce = true;
                throw new \RuntimeException('Synthetic rollback after recipient and token writes');
            }
        });

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $payload = [
            'token' => $fragment['token'],
            'bank_name' => 'Test Bank',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TEST BUYER',
            'confirmed' => true,
        ];
        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/submit'), $payload)
            ->assertServerError();
        $this->assertTrue($failedOnce);
        $this->assertNull($case->fresh()->bank_account_number);
        $this->assertSame($digest, $voucher->fresh()->recipient_link_hash);
        $this->assertSame(0, AfterSaleRequestEvent::query()->where('after_sale_request_id', $case->id)->where('event_type', 'bank_account_updated')->count());

        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/inspect'), ['token' => $fragment['token']])
            ->assertOk()->assertJsonPath('data.amount_dong', 100000);
        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/submit'), $payload)
            ->assertOk()->assertJsonPath('data.submitted', true);
        $this->assertNull($voucher->fresh()->recipient_link_hash);
        $this->assertSame('1234567890', $case->fresh()->bank_account_number);
        $this->assertNotSame('1234567890', DB::table('after_sale_requests')->where('id', $case->id)->value('bank_account_number'));
        $this->assertSame(1, AfterSaleRequestEvent::query()->where('after_sale_request_id', $case->id)->where('event_type', 'bank_account_updated')->count());
        $this->assertSame(OrderRefund::APPROVED, $voucher->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/submit'), $payload)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_link_migration_can_roll_back_and_reapply(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_29_000001_add_recipient_links_to_order_refunds.php');
        $columns = ['recipient_link_hash', 'recipient_email_hash', 'recipient_link_expires_at'];
        $this->assertTrue(Schema::hasColumns('order_refunds', $columns));
        $migration->down();
        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('order_refunds', $column));
        }
        $migration->up();
        $this->assertTrue(Schema::hasColumns('order_refunds', $columns));
    }
}
