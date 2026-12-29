<?php

namespace Tests\Feature;

use App\Mail\CustomerLoginOtpMail;
use App\Mail\OrderRefundMail;
use App\Mail\OrderStatusMail;
use App\Models\BankHubConnection;
use App\Models\InventoryLevel;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderServiceRequest;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TenantApiTestCase;

class MerchantVietQrCancellationTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([]);
        config(['services.sepay_bank_hub' => ['enabled' => true, 'simulation_enabled' => true, 'client_id' => 'sandbox-id', 'client_secret' => 'sandbox-secret', 'ipn_key' => 'sandbox-ipn-key']]);
    }

    public function test_ipn_wins_then_cancel_releases_stock_and_creates_exactly_one_pending_refund(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        Subscription::where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->notify($ipn);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $show = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk()
            ->assertJsonPath('data.merchant_cancellation.allowed', true)
            ->assertJsonPath('data.merchant_cancellation.refund_dong', 100000);
        $this->assertContains('cancel', $show->json('data.allowed_actions'));
        $this->cancel($order)->assertOk();
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertReleased($level, $reservation);
        $refund = OrderRefund::query()->sole();
        $this->assertSame(100000, $refund->amount_dong);
        $this->assertSame($order->id, $refund->cancellation_order_id);
        $this->assertSame('pending', $refund->status);
        $this->assertTrue($refund->is_sandbox);
        $this->assertFalse($refund->recipient_required);
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->assertDatabaseHas('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_requested', 'amount_dong' => 100000]);
        $this->assertSame(1, PaymentEvent::where('event_type', 'refund_requested')->count());
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/reject"), ['reason' => 'Not proceeding'])->assertUnprocessable();
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/approve"))->assertOk();
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/confirm"), ['reference' => 'REFUND-PROOF', 'proof_note' => 'Verified manual transfer'])->assertOk();
        $this->assertSame('refunded', $order->fresh()->financial_status);
        Http::assertNothingSent();
    }

    public function test_unpaid_cancel_wins_and_late_ipn_does_not_reopen_or_release_twice(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $order->update(['customer_email' => 'unpaid-cancel@example.test']);
        Subscription::where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->cancel($order)->assertOk();
        $this->notify($ipn);
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->financial_status);
        $this->assertDatabaseCount('order_refunds', 0);
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->assertReleased($level, $reservation);
        $exception = PaymentReconciliation::query()->where('order_id', $order->id)->sole();
        $this->assertContains($exception->issue, ['order_not_pending', 'late']);
        Http::assertNothingSent();
    }

    public function test_cod_cancellation_does_not_request_bank_recipient(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation] = $this->fixture($tenant->id);
        $order->bankHubPayment()->delete();
        $order->update(['payment_method' => 'cod', 'customer_email' => 'cod-cancel@example.test']);

        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertDatabaseCount('order_refunds', 0);
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->assertReleased($level, $reservation);
    }

    public function test_paid_cancel_requires_matching_evidence_and_unfulfilled_status(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $order->update(['financial_status' => 'paid']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_payment_evidence_missing');
        $order->update(['financial_status' => 'pending']);
        $this->notify($ipn);
        $order->update(['fulfillment_status' => 'fulfilled']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_after_dispatch');
        $this->assertDatabaseCount('order_refunds', 0);
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertSame(2, (int) $level->fresh()->committed);
    }

    public function test_previous_confirmed_refund_is_subtracted_but_unresolved_refund_blocks_cancellation(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $manual = OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 25000, 'reason' => 'Previous partial refund', 'status' => 'pending', 'is_sandbox' => true, 'requested_by' => $owner->id]);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $manual->update(['status' => 'approved']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $this->assertSame('reserved', $reservation->fresh()->status);
        $manual->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $hold = OrderServiceRequest::create(['order_id' => $order->id, 'type' => 'refund', 'status' => 'pending', 'amount_dong' => 10000, 'reason' => 'Unresolved request', 'idempotency_key' => Str::uuid()->toString()]);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $hold->update(['status' => 'rejected']);
        $this->cancel($order)->assertOk();
        $this->assertSame(75000, OrderRefund::where('cancellation_order_id', $order->id)->sole()->amount_dong);
        $this->assertReleased($level, $reservation);
    }

    public function test_read_only_member_cannot_cancel_or_see_cancel_action(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view']]);
        Sanctum::actingAs($staff);
        $show = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertNotContains('cancel', $show->json('data.allowed_actions'));
        $show->assertJsonMissingPath('data.merchant_cancellation');
        $this->cancel($order)->assertForbidden();
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertDatabaseCount('order_refunds', 0);
    }

    public function test_fully_refunded_order_does_not_create_another_refund(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 100000, 'reason' => 'Previous full refund', 'status' => 'confirmed', 'confirmed_at' => now(), 'is_sandbox' => true, 'requested_by' => $owner->id]);
        $order->update(['financial_status' => 'refunded']);
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->financial_status);
        $this->assertDatabaseCount('order_refunds', 1);
        $this->assertDatabaseMissing('order_refunds', ['cancellation_order_id' => $order->id]);
        $this->assertReleased($level, $reservation);
    }

    public function test_failure_releasing_reservation_rolls_back_refund_and_order_state(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $order->update(['customer_email' => 'rollback@example.test']);
        $reservation->update(['quantity' => 1]);
        $this->cancel($order)->assertUnprocessable();
        $this->assertSame('open', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertSame(2, (int) $level->fresh()->committed);
        $this->assertDatabaseCount('order_refunds', 0);
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_requested']);
        Mail::assertNotQueued(OrderRefundMail::class);
    }

    public function test_cancellation_marker_migration_rolls_back_and_reapplies(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_26_100001_add_cancellation_order_id_to_order_refunds.php');
        $this->assertTrue(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
    }

    public function test_recipient_migration_rolls_back_and_reapplies_with_legacy_default(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_27_040001_add_recipient_to_order_refunds.php');
        $columns = ['recipient_required', 'bank_name', 'bank_account_number', 'bank_account_holder', 'recipient_submitted_at'];
        $this->assertTrue(Schema::hasColumns('order_refunds', $columns));
        $migration->down();
        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('order_refunds', $column));
        }
        $migration->up();
        $this->assertTrue(Schema::hasColumns('order_refunds', $columns));
    }

    public function test_paid_guest_cancel_sends_one_secure_mail_and_requires_own_customer_recipient_before_approval(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        $email = 'refund-guest@example.test';
        $order->update(['customer_email' => $email]);
        $this->notify($ipn);

        $this->cancel($order)->assertOk();
        $this->cancel($order)->assertOk();
        $refund = OrderRefund::query()->sole();
        $this->assertTrue($refund->recipient_required);
        Mail::assertQueued(OrderRefundMail::class, 1);
        Mail::assertQueued(OrderRefundMail::class, function (OrderRefundMail $mail) use ($domain, $email): bool {
            return $mail->hasTo($email)
                && $mail->stage === OrderRefundMail::STAGE_REQUEST_BANK_INFO
                && $mail->amountDong === 100000
                && parse_url((string) $mail->orderUrl, PHP_URL_HOST) === $domain
                && parse_url((string) $mail->orderUrl, PHP_URL_PATH) === '/refund/recipient'
                && parse_url((string) $mail->orderUrl, PHP_URL_QUERY) === null
                && preg_match('/^token=[a-f0-9]{64}$/D', (string) parse_url((string) $mail->orderUrl, PHP_URL_FRAGMENT)) === 1
                && $mail->afterCommit === true;
        });
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/approve"))
            ->assertUnprocessable()->assertJsonPath('code', 'refund_recipient_missing');

        $this->getJson($this->adminUrl("admin/refunds/{$refund->id}/recipient"))
            ->assertOk()->assertJsonPath('data', null);

        $endpoint = $this->tenantUrl($domain, "customer/orders/{$order->order_number}/cancellation-refund");
        $this->app['auth']->forgetGuards();
        $this->getJson($endpoint)->assertUnauthorized();

        $otherToken = $this->loginBuyerForRefund($domain, 'other-refund@example.test');
        $this->withHeader('Authorization', 'Bearer '.$otherToken)->getJson($endpoint)->assertNotFound();
        $this->patchJson($endpoint, [
            'bank_name' => 'Test Bank',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TEST ACCOUNT',
            'confirmed' => true,
        ])->assertNotFound();

        $token = $this->loginBuyerForRefund($domain, $email);
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson($endpoint)
            ->assertOk()->assertJsonPath('data.recipient_required', true)
            ->assertJsonPath('data.recipient_submitted', false)
            ->assertJsonPath('data.recipient_editable', true);

        $payload = [
            'bank_name' => 'Test Bank',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TEST ACCOUNT',
            'confirmed' => true,
        ];
        $this->patchJson($endpoint, array_replace($payload, ['bank_account_number' => 'bad']))->assertUnprocessable();
        $this->patchJson($endpoint, $payload)->assertOk()
            ->assertJsonPath('data.recipient_submitted', true)
            ->assertJsonPath('data.bank_account_last4', '7890')
            ->assertJsonMissingPath('data.bank_account_number')
            ->assertJsonMissingPath('data.bank_account_holder');
        $row = DB::table('order_refunds')->where('id', $refund->id)->first();
        $this->assertNotNull($row);
        $this->assertNotSame($payload['bank_account_number'], $row->bank_account_number);
        $this->assertNotSame($payload['bank_account_holder'], $row->bank_account_holder);
        $this->assertArrayNotHasKey('bank_account_number', $refund->fresh()->toArray());
        $this->assertArrayNotHasKey('bank_account_holder', $refund->fresh()->toArray());
        $this->publicRecipientRequest($domain, 'inspect', $this->recipientTokenFromMail($email))->assertNotFound();

        // A session for the other tenant cannot access this buyer's refund.
        [$otherTenant, $otherUser, $otherDomain] = $this->actingAsTenantRole();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson($this->tenantUrl($otherDomain, "customer/orders/{$order->order_number}/cancellation-refund"))
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view', 'orders.update_status']]);
        $this->withHeader('Authorization', 'Bearer '.$staff->createToken('merchant-test')->plainTextToken);
        $this->withHeader('X-Tenant-Id', $tenant->id);
        $this->getJson($this->adminUrl("admin/refunds/{$refund->id}/recipient"))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $ownerToken = $owner->createToken('owner-test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$ownerToken);
        $this->getJson($this->adminUrl('admin/refunds'))
            ->assertOk()->assertJsonPath('data.0.recipient_submitted', true)
            ->assertJsonMissingPath('data.0.bank_account_number')
            ->assertJsonMissingPath('data.0.bank_account_holder');
        $this->getJson($this->adminUrl("admin/refunds/{$refund->id}/recipient"))
            ->assertOk()->assertJsonPath('data.bank_account_number', $payload['bank_account_number'])
            ->assertJsonPath('data.bank_account_holder', $payload['bank_account_holder']);
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/approve"))->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token);
        $this->patchJson($endpoint, $payload)->assertUnprocessable()->assertJsonPath('code', 'refund_recipient_not_editable');
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.recipient_editable', false);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken);
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/confirm"), ['reference' => 'REFUND-RECIPIENT-PROOF', 'proof_note' => 'Verified manual transfer'])->assertOk();
        $this->assertSame('refunded', $order->fresh()->financial_status);
        $this->getJson($this->adminUrl("admin/refunds/{$refund->id}/recipient"))->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_cancel_mail_uses_authenticated_account_email_not_arbitrary_checkout_contact(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        [, $customer] = $this->createCustomerAccountFixture('authenticated-buyer@example.test');
        $order->update(['customer_id' => $customer->id, 'customer_email' => 'checkout-contact@example.test']);
        $this->notify($ipn);
        $this->cancel($order)->assertOk();

        Mail::assertQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo('authenticated-buyer@example.test'));
        Mail::assertNotQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo('checkout-contact@example.test'));
    }

    public function test_new_recipient_mail_queue_failure_does_not_undo_cancellation_or_refund_obligation(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $order->update(['customer_email' => 'mail-failure@example.test']);
        $this->notify($ipn);

        // Mock only the new message failure. The ordinary order cancellation
        // notification still follows its existing queue path.
        $pendingMail = Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('queue')->with(Mockery::type(OrderStatusMail::class))->andReturn(null);
        $pendingMail->shouldReceive('queue')->once()->with(Mockery::on(fn ($mail) => $mail instanceof OrderRefundMail
            && $mail->stage === OrderRefundMail::STAGE_REQUEST_BANK_INFO))->andThrow(new \RuntimeException('Mock queue unavailable'));
        Mail::shouldReceive('to')->with('mail-failure@example.test')->andReturn($pendingMail);

        $this->cancel($order)->assertOk();
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertReleased($level, $reservation);
        $refund = OrderRefund::query()->sole();
        $this->assertTrue($refund->recipient_required);
        $this->assertSame(OrderRefund::PENDING, $refund->status);
    }

    public function test_guest_recipient_link_is_single_use_and_only_records_recipient_details(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        $email = 'guest-bank-info@example.test';
        $order->update(['customer_email' => $email]);
        $this->notify($ipn);
        $this->cancel($order)->assertOk();
        $refund = OrderRefund::query()->sole();
        $token = $this->recipientTokenFromMail($email);
        $row = DB::table('order_refunds')->where('id', $refund->id)->first();
        $this->assertNotNull($row->recipient_link_hash);
        $this->assertNotSame($token, $row->recipient_link_hash);
        $this->assertNotSame($email, $row->recipient_email_hash);
        $this->assertSame(64, strlen((string) $row->recipient_link_hash));
        $this->assertArrayNotHasKey('recipient_link_hash', $refund->toArray());
        $this->assertArrayNotHasKey('recipient_email_hash', $refund->toArray());
        $this->assertArrayNotHasKey('recipient_link_hash', $refund->toApiArray());

        // Opening a link (and mail scanner GET requests) must not consume it.
        // The browser fragment is never included in the HTTP request.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        foreach (['inspect', 'submit'] as $action) {
            $this->getJson($this->tenantUrl($domain, 'refund-recipient-links/'.$action))
                ->assertMethodNotAllowed();
        }
        $this->assertSame($row->recipient_link_hash, $refund->fresh()->recipient_link_hash);
        $this->assertNull($refund->fresh()->recipient_submitted_at);

        $inspect = $this->publicRecipientRequest($domain, 'inspect', $token);
        $inspect->assertOk()->assertJsonPath('data.amount_dong', 100000)
            ->assertJsonPath('data.order_number', $order->order_number);
        $inspect->assertJsonStructure(['data' => ['store_name', 'order_number', 'amount_dong']]);
        $this->assertIsString($inspect->json('data.store_name'));
        $this->assertEqualsCanonicalizing(['store_name', 'order_number', 'amount_dong'], array_keys($inspect->json('data')));
        $this->assertStringContainsString('no-store', (string) $inspect->headers->get('Cache-Control'));

        $payload = $this->recipientBankFixture();
        $this->publicRecipientRequest($domain, 'submit', $token, array_replace($payload, ['bank_account_number' => 'not-digits']))
            ->assertUnprocessable()->assertJsonValidationErrors('bank_account_number');
        $this->publicRecipientRequest($domain, 'submit', $token, array_replace($payload, ['confirmed' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->publicRecipientRequest($domain, 'inspect', $token)->assertOk();
        $this->assertSame($row->recipient_link_hash, $refund->fresh()->recipient_link_hash);
        $this->assertNull($refund->fresh()->recipient_submitted_at);
        $this->assertNull($refund->fresh()->bank_account_number);
        $paymentEventsBefore = PaymentEvent::query()->count();
        $this->publicRecipientRequest($domain, 'submit', $token, array_merge($payload, ['amount_dong' => 1, 'status' => 'confirmed']))
            ->assertOk()->assertJsonPath('data.submitted', true)
            ->assertJsonMissingPath('data.bank_account_number')->assertJsonMissingPath('data.bank_account_holder');
        $refund->refresh();
        $this->assertSame($payload['bank_name'], $refund->bank_name);
        $this->assertSame($payload['bank_account_number'], $refund->bank_account_number);
        $this->assertSame($payload['bank_account_holder'], $refund->bank_account_holder);
        $this->assertNotNull($refund->recipient_submitted_at);
        $row = DB::table('order_refunds')->where('id', $refund->id)->first();
        $this->assertNotSame($payload['bank_name'], $row->bank_name);
        $this->assertNotSame($payload['bank_account_number'], $row->bank_account_number);
        $this->assertNotSame($payload['bank_account_holder'], $row->bank_account_holder);
        $this->assertSame('pending', $refund->status);
        $this->assertSame(100000, $refund->amount_dong);
        $this->assertSame('paid', $order->fresh()->financial_status);

        $this->publicRecipientRequest($domain, 'inspect', $token)->assertNotFound();
        $this->publicRecipientRequest($domain, 'submit', $token, array_replace($payload, ['bank_account_number' => '4321098765']))->assertNotFound();
        $this->assertSame($payload['bank_account_number'], $refund->fresh()->bank_account_number);
        $this->assertDatabaseCount('order_refunds', 1);
        $this->assertSame($paymentEventsBefore, PaymentEvent::query()->count());
        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->postJson($this->adminUrl("admin/refunds/{$refund->id}/recipient-link"))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_guest_recipient_link_rejects_invalid_expired_wrong_shop_and_changed_email(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        $email = 'original-refund-contact@example.test';
        $order->update(['customer_email' => $email]);
        $this->notify($ipn);
        $this->cancel($order)->assertOk();
        $refund = OrderRefund::query()->sole();
        $token = $this->recipientTokenFromMail($email);
        $payload = $this->recipientBankFixture();
        [, , $otherDomain] = $this->actingAsTenantRole();

        // TenantApiTestCase shares SQLite across tenants. The other host thus
        // sees identical local order/refund IDs, making the binding regression
        // stricter than merely testing that an absent row returns 404.
        $this->assertSame($refund->id, OrderRefund::query()->sole()->id);
        $this->publicRecipientRequest($otherDomain, 'inspect', $token)->assertNotFound();
        $this->publicRecipientRequest($otherDomain, 'submit', $token, $payload)->assertNotFound();
        $this->postJson($this->tenantUrl($otherDomain, 'refund-recipient-links/inspect'), ['token' => $token], ['X-Tenant-Host' => $domain])->assertNotFound();
        // The real storefront calls the shared API gateway with its verified
        // storefront host. The gateway path must work, but cannot be used
        // with the wrong shop header.
        $this->postJson($this->adminUrl('refund-recipient-links/inspect'), ['token' => $token], ['X-Tenant-Host' => $otherDomain])->assertNotFound();
        $this->postJson($this->adminUrl('refund-recipient-links/inspect'), ['token' => $token], ['X-Tenant-Host' => $domain])->assertOk();
        $this->postJson($this->adminUrl('refund-recipient-links/inspect'), ['token' => $token])->assertNotFound();
        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/inspect').'?token='.$token)->assertNotFound();
        $this->publicRecipientRequest($domain, 'inspect', str_repeat('0', 64))->assertNotFound();
        $this->publicRecipientRequest($domain, 'submit', str_repeat('0', 64), $payload)->assertNotFound();
        $this->publicRecipientRequest($domain, 'inspect', $token)->assertOk();

        $order->update(['customer_email' => 'changed-refund-contact@example.test']);
        $this->publicRecipientRequest($domain, 'inspect', $token)->assertNotFound();
        $this->publicRecipientRequest($domain, 'submit', $token, $payload)->assertNotFound();
        $order->update(['customer_email' => $email]);

        $this->travel(25)->hours();
        $this->publicRecipientRequest($domain, 'inspect', $token)->assertNotFound();
        $this->publicRecipientRequest($domain, 'submit', $token, $payload)->assertNotFound();
        $this->travelBack();
        $this->assertNull($refund->fresh()->recipient_submitted_at);
        $this->assertNull($refund->fresh()->bank_account_number);
        Http::assertNothingSent();
    }

    public function test_only_owner_may_rotate_recipient_link_and_resend_to_trusted_contact(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        $email = 'resend-to-original@example.test';
        $order->update(['customer_email' => $email]);
        $this->notify($ipn);
        $this->cancel($order)->assertOk();
        $refund = OrderRefund::query()->sole();
        $oldToken = $this->recipientTokenFromMail($email);
        $endpoint = $this->adminUrl("admin/refunds/{$refund->id}/recipient-link");

        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view', 'orders.update_status']]);
        Sanctum::actingAs($staff);
        $this->postJson($endpoint)->assertForbidden();
        Mail::assertQueued(OrderRefundMail::class, 1);

        [$foreignTenant] = $this->actingAsTenantRole();
        // Shared test SQLite deliberately exposes A's local numeric voucher
        // to B. B's owner still cannot rotate A's existing binding.
        $this->assertSame($refund->id, OrderRefund::query()->sole()->id);
        $this->postJson($endpoint)->assertUnprocessable();
        Mail::assertQueued(OrderRefundMail::class, 1);
        $this->assertSame($oldToken, $this->recipientTokenFromMail($email));
        $this->assertNotSame($tenant->id, $foreignTenant->id);

        // Rotate a still-valid link; an expired-only test could pass even if
        // rotation failed to revoke the old credential.
        $this->travel(2)->minutes();
        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenant->id)->postJson($endpoint, ['email' => 'wrong-recipient@example.test'])
            ->assertAccepted()->assertJsonPath('data.queued', true);
        Mail::assertQueued(OrderRefundMail::class, 2);
        Mail::assertNotQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo('wrong-recipient@example.test'));
        $newToken = $this->recipientTokenFromMail($email);
        $this->assertNotSame($oldToken, $newToken);
        $this->publicRecipientRequest($domain, 'inspect', $oldToken)->assertNotFound();
        $this->publicRecipientRequest($domain, 'inspect', $newToken)->assertOk();
        $this->publicRecipientRequest($domain, 'submit', $newToken, $this->recipientBankFixture())->assertOk();
        Http::assertNothingSent();
        $this->travelBack();
    }

    private function publicRecipientRequest(string $domain, string $action, string $token, array $payload = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        // No customer, merchant bearer token, or tenant ID. Only the public
        // host and emailed capability are sent by the new storefront page.
        $this->flushHeaders();

        return $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/'.$action), ['token' => $token, ...$payload]);
    }

    private function recipientTokenFromMail(string $email): string
    {
        $mail = Mail::queued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo($email)
            && $mail->stage === OrderRefundMail::STAGE_REQUEST_BANK_INFO)->last();
        $this->assertInstanceOf(OrderRefundMail::class, $mail);
        $fragment = parse_url((string) $mail->orderUrl, PHP_URL_FRAGMENT);
        $this->assertMatchesRegularExpression('/^token=[a-f0-9]{64}$/D', (string) $fragment);

        return substr((string) $fragment, strlen('token='));
    }

    private function recipientBankFixture(): array
    {
        return [
            'bank_name' => 'Test Bank',
            'bank_account_number' => '9876543210',
            'bank_account_holder' => 'TEST ACCOUNT',
            'confirmed' => true,
        ];
    }

    public function test_logging_mailer_never_receives_secret_link_and_obligation_is_preserved(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, , , $ipn] = $this->fixture($tenant->id);
        $order->update(['customer_email' => 'log-guard@example.test']);
        $this->notify($ipn);
        config(['mail.default' => 'log']);
        $this->cancel($order)->assertOk();
        $refund = OrderRefund::query()->sole();
        $this->assertTrue($refund->recipient_required);
        $this->assertNull($refund->recipient_link_hash);
        Mail::assertNotQueued(OrderRefundMail::class);

        config(['mail.default' => 'failover']); // Built-in fallback includes the logging transport.
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/recipient-link"))->assertServiceUnavailable();
        Mail::assertNotQueued(OrderRefundMail::class);

        config(['mail.default' => 'array']); // An allowed in-memory transport only during tests.
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/recipient-link"))->assertAccepted();
        Mail::assertQueued(OrderRefundMail::class, 1);
    }

    private function loginBuyerForRefund(string $domain, string $email): string
    {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '');
        $this->postJson($this->tenantUrl($domain, 'customer/otp/request'), ['email' => $email])->assertOk();
        $code = null;
        Mail::assertSent(CustomerLoginOtpMail::class, function (CustomerLoginOtpMail $mail) use ($email, &$code): bool {
            if ($mail->email !== $email) {
                return false;
            }
            $code = $mail->code;

            return true;
        });
        $response = $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), ['email' => $email, 'code' => $code])->assertOk();
        $this->app['auth']->forgetGuards();

        return (string) $response->json('token');
    }

    private function fixture(string $tenantId): array
    {
        $variant = $this->makeCheckoutVariant('50000', 3);
        $order = Order::create(['order_number' => 'ORD-'.Str::random(12), 'customer_name' => 'Test customer', 'customer_phone' => '0901234567', 'shipping_address' => ['address' => 'Test street'], 'payment_method' => 'banking', 'subtotal' => 100000, 'grand_total' => 100000]);
        $order->items()->create(['variant_id' => $variant->id, 'product_name' => 'Test product', 'sku' => $variant->sku, 'quantity' => 2, 'price' => 50000, 'total' => 100000]);
        $location = Location::create(['name' => 'Test warehouse', 'code' => 'WH-TEST', 'is_default' => true, 'is_active' => true, 'is_fulfillment' => true]);
        $level = InventoryLevel::create(['location_id' => $location->id, 'variant_id' => $variant->id, 'on_hand' => 5, 'committed' => 2, 'available' => 3]);
        $reservation = InventoryReservation::create(['checkout_id' => $order->order_number, 'location_id' => $location->id, 'variant_id' => $variant->id, 'quantity' => 2, 'status' => 'reserved', 'expires_at' => now()->addHour()]);
        $connection = BankHubConnection::create(['tenant_id' => $tenantId, 'company_xid' => Str::uuid()->toString(), 'account_xid' => Str::uuid()->toString(), 'bank_bin' => '970422', 'qr_status' => 'ready', 'bank_name' => 'MBBank', 'account_number' => '0123456789', 'account_holder' => 'TEST CUSTOMER', 'accounts_checked_at' => now()]);
        $payment = $order->bankHubPayment()->create(['transfer_code' => 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $order->order_number), 0, 16)), 'token_hash' => hash('sha256', Str::random(48)), 'account_xid' => $connection->account_xid, 'bank_bin' => $connection->bank_bin, 'bank_name' => $connection->bank_name, 'account_number' => $connection->account_number, 'account_holder' => $connection->account_holder, 'amount_vnd' => 100000]);

        return [$order, $level, $reservation, ['transfer_type' => 'credit', 'bank_account_xid' => $connection->account_xid, 'account_number' => $connection->account_number, 'transaction_id' => Str::uuid()->toString(), 'amount' => 100000, 'content' => $payment->transfer_code]];
    }

    private function notify(array $ipn): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $ipn, ['Authorization' => 'Apikey sandbox-ipn-key'])->assertOk();
    }

    private function cancel(Order $order): TestResponse
    {
        return $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled']);
    }

    private function assertReleased(InventoryLevel $level, InventoryReservation $reservation): void
    {
        $this->assertSame('released', $reservation->fresh()->status);
        $this->assertSame(5, (int) $level->fresh()->on_hand);
        $this->assertSame(0, (int) $level->fresh()->committed);
        $this->assertSame(5, (int) $level->fresh()->available);
    }
}
