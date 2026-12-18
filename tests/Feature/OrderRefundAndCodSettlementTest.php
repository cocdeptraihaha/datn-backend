<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Tenant\CodSettlementController;
use App\Http\Controllers\Api\Tenant\OrderRefundController;
use App\Http\Middleware\EnforceSupportAccess;
use App\Http\Middleware\InitializeTenancyForAdmin;
use App\Models\BankHubPayment;
use App\Models\CodSettlement;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Orders\PaymentNoticeService;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class OrderRefundAndCodSettlementTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const REFUND_KEYS = [
        'id', 'order_id', 'order_number', 'return_id', 'amount_dong', 'reason', 'status',
        'is_sandbox', 'requested_by', 'approved_by', 'approved_at', 'rejected_by',
        'rejected_at', 'rejection_reason', 'confirmed_by', 'confirmed_at', 'reference',
        'proof_note', 'created_at', 'updated_at',
    ];

    private const SETTLEMENT_KEYS = [
        'id', 'status', 'reference', 'note', 'received_dong', 'expected_dong',
        'difference_dong', 'actor_id', 'created_at', 'updated_at', 'items',
    ];

    private const SETTLEMENT_ITEM_KEYS = [
        'id', 'order_id', 'order_number', 'expected_dong', 'matched_dong',
        'difference_dong', 'status', 'created_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware([
            'host.scope:admin',
            'auth:sanctum',
            'token.actor:merchant',
            InitializeTenancyForAdmin::class,
            EnforceSupportAccess::class,
            'platform.maintenance:merchant_admin',
            'tenant.writable',
            'tenant.role:owner,admin,staff',
        ])->prefix('api/admin')->group(function (): void {
            Route::get('/refunds', [OrderRefundController::class, 'index'])
                ->middleware('tenant.permission:orders.view');
            Route::post('/orders/{id}/refunds', [OrderRefundController::class, 'store'])
                ->middleware('tenant.permission:orders.update_status');
            Route::post('/refunds/{id}/approve', [OrderRefundController::class, 'approve'])->whereNumber('id');
            Route::post('/refunds/{id}/reject', [OrderRefundController::class, 'reject'])->whereNumber('id');
            Route::post('/refunds/{id}/confirm', [OrderRefundController::class, 'confirm'])->whereNumber('id');
            Route::get('/cod-settlements', [CodSettlementController::class, 'index']);
            Route::post('/cod-settlements', [CodSettlementController::class, 'store']);
        });
    }

    public function test_refunds_cap_against_paid_and_reserved_amounts_release_on_reject_and_notify_on_confirm(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-1', 100000);
        $variant = $this->attachVariantItem($order);

        $first = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 60000,
            'reason' => 'Khách trả một phần',
        ])->assertCreated();

        $this->assertJsonKeys($first, self::REFUND_KEYS);
        $first->assertJsonPath('data.status', 'pending');
        $first->assertJsonPath('data.is_sandbox', false);
        $first->assertJsonPath('data.amount_dong', 60000);
        $firstId = $first->json('data.id');

        $second = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 40000,
            'reason' => 'Phần còn lại',
        ])->assertCreated();
        $secondId = $second->json('data.id');

        // Pending requests reserve the paid amount.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 1,
            'reason' => 'Vượt quá',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');

        // Rejecting releases only the reservation, never moves money.
        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/reject'), [
            'reason' => 'Không đủ chứng từ',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Không đủ chứng từ');

        $third = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 40000,
            'reason' => 'Lập lại yêu cầu',
        ])->assertCreated();

        // Approved requests keep reserving the paid amount.
        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/approve'))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 1,
            'reason' => 'Vượt quá',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');

        $spy = new class
        {
            public array $calls = [];

            public function notify(Order $order, string $event, string $id): void
            {
                $this->calls[] = [$order->id, $event, $id];
            }
        };
        $this->app->instance(PaymentNoticeService::class, $spy);

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/confirm'), [
            'reference' => 'BANK-RF-1',
            'proof_note' => 'Biên nhận chuyển khoản',
        ])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.reference', 'BANK-RF-1')
            ->assertJsonPath('data.proof_note', 'Biên nhận chuyển khoản');

        // Confirmed refunds remain counted against the paid cap.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 1,
            'reason' => 'Vượt quá',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');

        $this->assertSame([[$order->id, 'refunded', (string) $firstId]], $spy->calls);

        $this->assertSame(3, PaymentEvent::where('order_id', $order->id)
            ->whereIn('event_type', ['refund_requested', 'refund_approved', 'refund_confirmed'])
            ->where('meta->refund_id', $firstId)
            ->count());
        $this->assertDatabaseHas('payment_events', [
            'order_id' => $order->id,
            'event_type' => 'refund_rejected',
            'is_sandbox' => false,
        ]);

        // No restock or order status side effect.
        $this->assertSame(1, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(0, InventoryLevel::query()->count());
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertSame('completed', $order->fresh()->status);

        $index = $this->getJson($this->adminUrl('admin/refunds'))->assertOk();
        $this->assertEnvelope($index, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($index, self::REFUND_KEYS);
        $index->assertJsonPath('meta.total', 3);
        $this->assertNotNull($index->json('data.0.order_number'));
        $this->assertNotNull($third->json('data.id'));
    }

    public function test_refund_approval_rejection_and_confirmation_are_owner_only(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-2', 100000);

        $refundId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 20000,
            'reason' => 'Lỗi nhỏ',
        ])->assertCreated()->json('data.id');

        $admin = $this->actAsRole($tenant->id, 'admin');
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/approve'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/reject'), ['reason' => 'Không'])
            ->assertForbidden();
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/confirm'), [
            'reference' => 'X', 'proof_note' => 'Y',
        ])->assertForbidden();

        $staff = $this->actAsRole($tenant->id, 'staff', ['orders.view', 'orders.update_status']);
        $staffRequest = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 10000,
            'reason' => 'Nhân viên lập',
        ])->assertCreated();
        $this->postJson($this->adminUrl('admin/refunds/'.$staffRequest->json('data.id').'/approve'))
            ->assertForbidden();

        Sanctum::actingAs($owner);
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/approve'))
            ->assertOk()
            ->assertJsonPath('data.approved_by', $owner->id);

        $this->assertDatabaseHas('order_refunds', ['id' => $refundId, 'status' => 'approved']);
        $this->assertNotNull($admin->id);
        $this->assertNotNull($staff->id);
    }

    public function test_sandbox_banking_refund_is_flagged_isolated_and_capped_by_paid_transaction(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeSandboxBankingOrder('ORD-RF-SBX', 120000);

        $other = $this->makePaidCodOrder('ORD-RF-OTHER', 50000);
        $foreignReturn = OrderReturn::create([
            'order_id' => $other->id,
            'reason' => 'Khác đơn',
            'status' => 'pending',
        ]);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 50000,
            'reason' => 'Hoàn sandbox',
            'return_id' => $foreignReturn->id,
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_return');

        $localReturn = OrderReturn::create([
            'order_id' => $order->id,
            'reason' => 'Trả hàng',
            'status' => 'pending',
        ]);

        $response = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 50000,
            'reason' => 'Hoàn sandbox',
            'return_id' => $localReturn->id,
        ])->assertCreated();

        $this->assertJsonKeys($response, self::REFUND_KEYS);
        $response->assertJsonPath('data.is_sandbox', true)
            ->assertJsonPath('data.return_id', $localReturn->id);

        $this->assertDatabaseHas('payment_events', [
            'order_id' => $order->id,
            'event_type' => 'refund_requested',
            'is_sandbox' => true,
        ]);

        // Cap is the paid bank-hub transaction (120000), not the order total only.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 70001,
            'reason' => 'Vượt quá',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');
    }

    public function test_cod_settlement_matches_exact_batch_and_posts_existing_remittance_logic(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $first = $this->makePaidCodOrder('ORD-CS-1', 100000, remitted: false);
        $second = $this->makePaidCodOrder('ORD-CS-2', 150000, remitted: false);

        $response = $this->postJson($this->adminUrl('admin/cod-settlements'), [
            'order_ids' => [$first->id, $second->id],
            'received_amount' => 250000,
            'reference' => 'BANK-COD-1',
            'note' => 'Đợt 1',
        ])->assertCreated();

        $this->assertJsonKeys($response, self::SETTLEMENT_KEYS);
        $response->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.expected_dong', 250000)
            ->assertJsonPath('data.received_dong', 250000)
            ->assertJsonPath('data.difference_dong', 0)
            ->assertJsonPath('data.items.0.status', 'settled');
        $this->assertJsonListKeys($response, self::SETTLEMENT_ITEM_KEYS, 'data.items');

        foreach ([$first, $second] as $order) {
            $fresh = $order->fresh();
            $this->assertSame('paid', $fresh->financial_status);
            $this->assertSame((int) $order->cod_collected_dong, (int) $fresh->cod_remitted_dong);
            $this->assertSame('BANK-COD-1', $fresh->cod_remittance_reference);
            $this->assertNotNull($fresh->cod_remitted_at);
        }

        $this->assertSame(2, PaymentEvent::whereIn('order_id', [$first->id, $second->id])
            ->where('event_type', PaymentEvent::MERCHANT_REMITTED)
            ->count());

        // Re-posting the same orders is refused and does not create another batch.
        $this->postJson($this->adminUrl('admin/cod-settlements'), [
            'order_ids' => [$first->id],
            'received_amount' => 100000,
            'reference' => 'BANK-COD-2',
        ])->assertStatus(422)->assertJsonPath('code', 'already_remitted');
        $this->assertSame(1, CodSettlement::query()->count());
        $this->assertNotNull($owner->id);
        $this->assertNotNull($tenant->id);
    }

    public function test_cod_settlement_difference_is_recorded_without_mis_posting_and_is_owner_admin_only(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $first = $this->makePaidCodOrder('ORD-CS-3', 100000, remitted: false);
        $second = $this->makePaidCodOrder('ORD-CS-4', 150000, remitted: false);

        $response = $this->postJson($this->adminUrl('admin/cod-settlements'), [
            'order_ids' => [$first->id, $second->id],
            'received_amount' => 240000,
            'reference' => 'BANK-COD-SHORT',
        ])->assertCreated();

        $this->assertJsonKeys($response, self::SETTLEMENT_KEYS);
        $response->assertJsonPath('data.status', 'discrepancy')
            ->assertJsonPath('data.expected_dong', 250000)
            ->assertJsonPath('data.received_dong', 240000)
            ->assertJsonPath('data.difference_dong', -10000)
            ->assertJsonPath('data.items.0.status', 'discrepancy')
            ->assertJsonPath('data.items.0.matched_dong', 0);

        foreach ([$first, $second] as $order) {
            $fresh = $order->fresh();
            $this->assertSame('pending', $fresh->financial_status);
            $this->assertNull($fresh->cod_remitted_at);
            $this->assertNull($fresh->cod_remitted_dong);
        }

        $this->assertSame(0, PaymentEvent::whereIn('order_id', [$first->id, $second->id])->count());

        $staff = $this->actAsRole($tenant->id, 'staff', ['orders.view', 'orders.update_status']);
        $this->postJson($this->adminUrl('admin/cod-settlements'), [
            'order_ids' => [$first->id],
            'received_amount' => 100000,
            'reference' => 'STAFF-NO',
        ])->assertForbidden();
        $this->getJson($this->adminUrl('admin/cod-settlements'))->assertForbidden();

        $admin = $this->actAsRole($tenant->id, 'admin');
        $index = $this->getJson($this->adminUrl('admin/cod-settlements'))->assertOk();
        $this->assertEnvelope($index, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($index, self::SETTLEMENT_KEYS);
        $index->assertJsonPath('meta.total', 1);
        $this->assertJsonListKeys($index, self::SETTLEMENT_ITEM_KEYS, 'data.0.items');

        $this->assertNotNull($staff->id);
        $this->assertNotNull($admin->id);
        $this->assertNotNull($owner->id);
    }

    public function test_confirmed_reference_is_trimmed_unique_and_duplicate_is_rejected(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-UNIQ', 200000);

        $firstId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 30000,
            'reason' => 'Hoàn lần 1',
        ])->assertCreated()->json('data.id');

        $secondId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 40000,
            'reason' => 'Hoàn lần 2',
        ])->assertCreated()->json('data.id');

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/approve'))->assertOk();
        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/approve'))->assertOk();

        $spy = new class
        {
            public int $calls = 0;

            public function notify(Order $order, string $event, string $reference): void
            {
                $this->calls++;
            }
        };
        $this->app->instance(PaymentNoticeService::class, $spy);

        $confirmed = $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/confirm'), [
            'reference' => '  BANK-UNIQ-1  ',
            'proof_note' => '  Biên nhận 1  ',
        ])->assertOk();

        $confirmed->assertJsonPath('data.reference', 'BANK-UNIQ-1')
            ->assertJsonPath('data.proof_note', 'Biên nhận 1');

        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/confirm'), [
            'reference' => ' BANK-UNIQ-1 ',
            'proof_note' => 'Biên nhận 2',
        ])->assertStatus(409)->assertJsonPath('code', 'duplicate_reference');

        $second = OrderRefund::query()->findOrFail($secondId);
        $this->assertSame(OrderRefund::APPROVED, $second->status);
        $this->assertNull($second->reference);
        $this->assertNull($second->confirmed_at);

        // Trimmed-blank reference or proof note fails validation and stays approved.
        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/confirm'), [
            'reference' => '   ',
            'proof_note' => 'Biên nhận 2',
        ])->assertStatus(422)->assertJsonValidationErrors(['reference']);

        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/confirm'), [
            'reference' => 'BANK-UNIQ-2',
            'proof_note' => '   ',
        ])->assertStatus(422)->assertJsonValidationErrors(['proof_note']);

        $this->assertSame(OrderRefund::APPROVED, $second->fresh()->status);
        $this->assertSame(1, $spy->calls);
        $this->assertSame(1, PaymentEvent::query()
            ->where('order_id', $order->id)
            ->where('event_type', 'refund_confirmed')
            ->where('evidence_reference', 'BANK-UNIQ-1')
            ->count());
    }

    public function test_order_refund_reference_is_nullable_unique_in_database(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-DBUNIQ', 200000);

        $first = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 10000,
            'reason' => 'A',
            'status' => OrderRefund::APPROVED,
        ]);
        $second = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 10000,
            'reason' => 'B',
            'status' => OrderRefund::APPROVED,
        ]);

        // Nullable references may repeat while not confirmed.
        $this->assertNull($first->reference);
        $this->assertNull($second->reference);

        DB::table('order_refunds')->where('id', $first->id)->update(['reference' => 'DB-UNIQ']);

        $caught = false;

        try {
            DB::table('order_refunds')->where('id', $second->id)->update(['reference' => 'DB-UNIQ']);
        } catch (UniqueConstraintViolationException) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Confirmed reference must be unique within the tenant.');
    }

    public function test_partial_refunds_notify_inside_transaction_with_numeric_id_and_confirmed_total(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-PARTIAL', 100000);

        $firstId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 30000,
            'reason' => 'Hoàn lần 1',
        ])->assertCreated()->json('data.id');

        $secondId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 20000,
            'reason' => 'Hoàn lần 2',
        ])->assertCreated()->json('data.id');

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/approve'))->assertOk();
        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/approve'))->assertOk();

        $spy = new class
        {
            public array $calls = [];

            public function notify(Order $order, string $event, string $reference): void
            {
                $confirmed = (int) OrderRefund::query()
                    ->where('order_id', $order->id)
                    ->where('status', OrderRefund::CONFIRMED)
                    ->sum('amount_dong');

                $this->calls[] = [
                    'order_id' => $order->id,
                    'event' => $event,
                    'reference' => $reference,
                    'confirmed_dong' => $confirmed,
                    'status' => OrderRefund::query()->findOrFail((int) $reference)->status,
                ];
            }
        };
        $this->app->instance(PaymentNoticeService::class, $spy);

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/confirm'), [
            'reference' => 'BANK-PART-1',
            'proof_note' => 'Chứng từ 1',
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/confirm'), [
            'reference' => 'BANK-PART-2',
            'proof_note' => 'Chứng từ 2',
        ])->assertOk();

        $this->assertCount(2, $spy->calls);
        $this->assertSame((string) $firstId, $spy->calls[0]['reference']);
        $this->assertSame((string) $secondId, $spy->calls[1]['reference']);
        $this->assertTrue(ctype_digit($spy->calls[0]['reference']));
        $this->assertTrue(ctype_digit($spy->calls[1]['reference']));
        $this->assertSame('refunded', $spy->calls[0]['event']);
        $this->assertSame(30000, $spy->calls[0]['confirmed_dong']);
        $this->assertSame(OrderRefund::CONFIRMED, $spy->calls[0]['status']);
        $this->assertSame(50000, $spy->calls[1]['confirmed_dong']);
        $this->assertSame(OrderRefund::CONFIRMED, $spy->calls[1]['status']);

        // Money state on the order is untouched by partial refunds.
        $fresh = $order->fresh();
        $this->assertSame('paid', $fresh->financial_status);
        $this->assertSame('completed', $fresh->status);
        $this->assertSame(100000, (int) $fresh->cod_remitted_dong);
        $this->assertSame('REM-ORD-RF-PARTIAL', $fresh->cod_remittance_reference);
        $this->assertSame(2, PaymentEvent::where('order_id', $order->id)
            ->where('event_type', 'refund_confirmed')
            ->count());
        $this->assertNotNull($owner->id);
        $this->assertNotNull($tenant->id);
    }

    public function test_confirmed_totals_are_rechecked_before_confirm(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-RECHECK', 100000);

        // Two legacy-approved 60k refunds exceed the 100k paid amount.
        $first = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 60000,
            'reason' => 'Đã duyệt quá hạn mức 1',
            'status' => OrderRefund::APPROVED,
            'requested_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
        $second = OrderRefund::create([
            'order_id' => $order->id,
            'amount_dong' => 60000,
            'reason' => 'Đã duyệt quá hạn mức 2',
            'status' => OrderRefund::APPROVED,
            'requested_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);

        $spy = new class
        {
            public int $calls = 0;

            public function notify(Order $order, string $event, string $reference): void
            {
                $this->calls++;
            }
        };
        $this->app->instance(PaymentNoticeService::class, $spy);

        $this->postJson($this->adminUrl('admin/refunds/'.$first->id.'/confirm'), [
            'reference' => 'BANK-RECHECK-1',
            'proof_note' => 'Chứng từ 1',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->postJson($this->adminUrl('admin/refunds/'.$second->id.'/confirm'), [
            'reference' => 'BANK-RECHECK-2',
            'proof_note' => 'Chứng từ 2',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');

        $this->assertSame(OrderRefund::APPROVED, $second->fresh()->status);
        $this->assertNull($second->fresh()->confirmed_at);
        $this->assertSame(1, $spy->calls);
        $this->assertSame(1, PaymentEvent::where('order_id', $order->id)
            ->where('event_type', 'refund_confirmed')
            ->count());
        $this->assertNotNull($tenant->id);
    }

    public function test_partial_refunds_write_notices_with_numeric_refund_id_and_each_refund_amount(): void
    {
        $this->actingAsTenantRole('owner');
        $customer = Customer::create(['name' => 'Khách hoàn', 'phone' => '0900000005']);
        $order = $this->makePaidCodOrder('ORD-RF-REALNOTICE', 100000);
        $order->update(['customer_id' => $customer->id]);

        $firstId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 30000,
            'reason' => 'Hoàn lần 1',
        ])->assertCreated()->json('data.id');

        $secondId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 20000,
            'reason' => 'Hoàn lần 2',
        ])->assertCreated()->json('data.id');

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/approve'))->assertOk();
        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/approve'))->assertOk();

        $this->postJson($this->adminUrl('admin/refunds/'.$firstId.'/confirm'), [
            'reference' => 'BANK-REAL-1',
            'proof_note' => 'Chứng từ 1',
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/refunds/'.$secondId.'/confirm'), [
            'reference' => 'BANK-REAL-2',
            'proof_note' => 'Chứng từ 2',
        ])->assertOk();

        $this->assertSame(4, PaymentNotice::query()->where('event', 'refunded')->count());
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'event' => 'refunded',
            'reference' => (string) $firstId,
            'amount_dong' => 30000,
            'recipient_type' => 'shop',
        ]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'event' => 'refunded',
            'reference' => (string) $firstId,
            'amount_dong' => 30000,
            'recipient_type' => 'customer',
        ]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'event' => 'refunded',
            'reference' => (string) $secondId,
            'amount_dong' => 20000,
            'recipient_type' => 'shop',
        ]);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $order->id,
            'event' => 'refunded',
            'reference' => (string) $secondId,
            'amount_dong' => 20000,
            'recipient_type' => 'customer',
        ]);
        $this->assertTrue(ctype_digit((string) $firstId));
        $this->assertTrue(ctype_digit((string) $secondId));
    }

    public function test_notice_failure_rolls_back_confirmed_refund_and_audit(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makePaidCodOrder('ORD-RF-NOTICEFAIL', 100000);

        $refundId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), [
            'amount' => 30000,
            'reason' => 'Hoàn có lỗi thông báo',
        ])->assertCreated()->json('data.id');

        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/approve'))->assertOk();

        $spy = new class
        {
            public function notify(Order $order, string $event, string $reference): void
            {
                throw new \RuntimeException('notice failed');
            }
        };
        $this->app->instance(PaymentNoticeService::class, $spy);

        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/confirm'), [
            'reference' => 'BANK-NOTICE-FAIL',
            'proof_note' => 'Chứng từ lỗi',
        ])->assertStatus(500);

        $refund = OrderRefund::query()->findOrFail($refundId);
        $this->assertSame(OrderRefund::APPROVED, $refund->status);
        $this->assertNull($refund->confirmed_at);
        $this->assertNull($refund->reference);
        $this->assertNull($refund->proof_note);

        $this->assertSame(0, PaymentEvent::where('order_id', $order->id)
            ->where('event_type', 'refund_confirmed')
            ->count());

        $fresh = $order->fresh();
        $this->assertSame('paid', $fresh->financial_status);
        $this->assertSame('completed', $fresh->status);
        $this->assertSame(100000, (int) $fresh->cod_remitted_dong);
    }

    private function actAsRole(string $tenantId, string $role, ?array $permissions = null): User
    {
        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenantId,
            'role' => $role,
            'permissions' => $permissions,
        ]);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', (string) $tenantId);

        return $user;
    }

    private function makePaidCodOrder(string $number, int $amount, bool $remitted = true): Order
    {
        $now = now();

        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000001',
            'status' => 'completed',
            'fulfillment_status' => 'delivered',
            'financial_status' => $remitted ? 'paid' : 'pending',
            'payment_method' => 'cod',
            'subtotal' => Money::toDecimal($amount),
            'grand_total' => Money::toDecimal($amount),
            'shipping_address' => ['address' => '1 Trần Phú'],
            'cod_collected_at' => $now,
            'cod_collection_reference' => 'COURIER-'.$number,
            'cod_collected_dong' => $amount,
            'cod_remitted_at' => $remitted ? $now : null,
            'cod_remittance_reference' => $remitted ? 'REM-'.$number : null,
            'cod_remitted_dong' => $remitted ? $amount : null,
        ]);
    }

    private function makeSandboxBankingOrder(string $number, int $amount): Order
    {
        $order = Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000002',
            'status' => 'completed',
            'fulfillment_status' => 'delivered',
            'financial_status' => 'paid',
            'payment_method' => 'banking',
            'subtotal' => Money::toDecimal($amount),
            'grand_total' => Money::toDecimal($amount),
            'shipping_address' => ['address' => '2 Trần Phú'],
        ]);

        BankHubPayment::create([
            'order_id' => $order->id,
            'transfer_code' => 'BH'.$order->id.'X'.strtoupper(Str::random(16)),
            'token_hash' => hash('sha256', 'token-'.$number),
            'account_xid' => (string) Str::uuid(),
            'bank_bin' => '970422',
            'bank_name' => 'MB',
            'account_number' => '0123456789',
            'account_holder' => 'Shop',
            'amount_vnd' => $amount,
            'transaction_id' => 'TX-'.$number,
            'paid_at' => now(),
        ]);

        PaymentEvent::create([
            'order_id' => $order->id,
            'event_type' => PaymentEvent::BANK_IPN_MATCHED,
            'actor_type' => 'system',
            'amount_dong' => $amount,
            'is_sandbox' => true,
            'evidence_type' => 'bank_ipn',
            'evidence_reference' => 'TX-'.$number,
            'occurred_at' => now(),
        ]);

        return $order;
    }

    private function attachVariantItem(Order $order): ProductVariant
    {
        $product = Product::create([
            'name' => 'Refund '.uniqid(),
            'slug' => 'rf-'.uniqid(),
            'base_price' => '100000.00',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'RF-'.uniqid(),
            'price' => '100000.00',
            'stock_quantity' => 1,
            'is_active' => true,
        ]);

        $order->items()->create([
            'variant_id' => $variant->id,
            'product_name' => 'Áo',
            'sku' => $variant->sku,
            'price' => '100000.00',
            'quantity' => 1,
            'total' => '100000.00',
        ]);

        return $variant;
    }
}
