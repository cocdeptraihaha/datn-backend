<?php

namespace Tests\Feature;

use App\Mail\AfterSaleRequestMail;
use App\Models\AfterSaleRequest;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class AfterSaleFlowTest extends TenantApiTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function makeVariant(Product $product, string $sku, int $price, int $stock): ProductVariant
    {
        $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => $sku, 'price' => Money::toDecimal($price), 'stock_quantity' => $stock, 'is_active' => true, 'options_summary' => ['size' => $sku]]);
        $location = Location::query()->where('code', 'default')->first()
            ?? Location::create(['name' => 'Kho mặc định', 'code' => 'default', 'address' => '12 Kho', 'is_default' => true, 'is_active' => true, 'is_fulfillment' => true]);
        InventoryLevel::create(['location_id' => $location->id, 'variant_id' => $variant->id, 'on_hand' => $stock, 'committed' => 0, 'available' => $stock, 'incoming' => 0]);

        return $variant;
    }

    private function deliveredOrder(int $customerId, array $lines, int $paid): array
    {
        $order = Order::create([
            'order_number' => 'ORD-AS-'.Str::upper(Str::random(6)), 'customer_id' => $customerId, 'customer_name' => 'Khách Đổi Trả',
            'customer_phone' => '0900000001', 'customer_email' => 'buyer-'.Str::lower(Str::random(5)).'@example.test', 'status' => 'completed',
            'financial_status' => 'paid', 'fulfillment_status' => 'delivered', 'payment_method' => 'cod',
            'subtotal' => Money::toDecimal(array_sum(array_map(fn ($l) => $l['price'] * $l['quantity'], $lines))),
            'discount_total' => Money::toDecimal(array_sum(array_map(fn ($l) => $l['price'] * $l['quantity'] - $l['net'], $lines))),
            'shipping_total' => '0.00', 'grand_total' => Money::toDecimal($paid), 'shipping_address' => ['street' => '1 Trần Phú', 'city' => 'HCM'],
            'delivered_at' => now()->subDay(), 'confirmed_at' => now()->subDays(3), 'cod_collected_at' => now()->subHours(2), 'cod_collected_dong' => $paid,
            'cod_remitted_at' => now()->subHour(), 'cod_remitted_dong' => $paid, 'cod_remittance_reference' => 'REM-'.Str::random(5),
        ]);
        $items = [];

        foreach ($lines as $line) {
            $items[] = $order->items()->create([
                'variant_id' => $line['variant']->id, 'product_name' => 'Sản phẩm '.$line['variant']->sku, 'variant_title' => $line['variant']->sku,
                'sku' => $line['variant']->sku, 'price' => Money::toDecimal($line['price']), 'quantity' => $line['quantity'],
                'total' => Money::toDecimal($line['price'] * $line['quantity']), 'discount_dong' => $line['price'] * $line['quantity'] - $line['net'], 'line_net_dong' => $line['net'],
            ]);
        }

        return [$order, $items];
    }

    private function customerToken(string $tenantId, string $email): array
    {
        [$account, $customer] = $this->createCustomerAccountFixture($email);

        return [$customer, $account->createToken('customer-test', ['customer', 'tenant:'.$tenantId])->plainTextToken];
    }

    private function asCustomer(string $method, string $domain, string $path, string $token, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $url = $this->tenantUrl($domain, $path);
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        return match ($method) {
            'get' => $this->getJson($url, $headers),
            'patch' => $this->patchJson($url, $data, $headers),
            default => $this->postJson($url, $data, $headers),
        };
    }

    private function asStaff(string $tenantId, array $permissions): void
    {
        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenantId, 'role' => 'staff', 'permissions' => $permissions]);
        $this->asMerchant($tenantId, $staff);
    }

    private function asMerchant(string $tenantId, User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenantId);
    }

    private function uploadCustomerEvidence(string $domain, string $token): int
    {
        $this->app['auth']->forgetGuards();
        $response = $this->post($this->tenantUrl($domain, 'customer/after-sales/evidence'), ['file' => UploadedFile::fake()->createWithContent('proof.png', base64_decode(self::PNG))], ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token])->assertCreated();

        return (int) $response->json('data.id');
    }

    private function createPayload(array $items, array $extra = []): array
    {
        return array_merge([
            'type' => 'exchange', 'reason_code' => 'size_mismatch', 'items' => $items,
            'shipping_address' => ['street' => '99 Lê Lợi', 'city' => 'HCM'], 'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ], $extra);
    }

    private function refundPayload(array $items, array $extra = []): array
    {
        return array_merge([
            'type' => 'refund_only', 'reason_code' => 'defective', 'items' => $items, 'amount_mode' => 'computed',
            'bank_name' => 'ACB', 'bank_account_number' => '0123456789', 'bank_account_holder' => 'A',
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ], $extra);
    }

    public function test_exchange_full_flow_holds_and_commits_stock_creates_linked_order_and_private_evidence(): void
    {
        Mail::fake();
        Storage::fake('local');
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'exchange@example.test');
        [$other, $otherToken] = $this->customerToken($tenant->id, 'other@example.test');
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'AO-L', 100000, 3);
        $replacement = $this->makeVariant($product, 'AO-XL', 100000, 5);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 2, 'price' => 100000, 'net' => 200000]], 200000);
        $item = $items[0];

        $elig = $this->asCustomer('get', $domain, 'customer/orders/'.$order->order_number.'/after-sales/eligibility', $token)->assertOk();
        $elig->assertJsonPath('data.eligible', true)->assertJsonPath('data.mode', 'delivered')
            ->assertJsonPath('data.items.0.eligible_quantity', 2);
        $this->assertContains($replacement->id, array_column($elig->json('data.items.0.replacement_variants'), 'id'));
        $this->asCustomer('get', $domain, 'customer/orders/'.$order->order_number.'/after-sales/eligibility', $otherToken)->assertNotFound();
        $evidenceId = $this->uploadCustomerEvidence($domain, $token);
        $this->app['auth']->forgetGuards();
        $this->get($this->tenantUrl($domain, 'customer/after-sales/evidence/'.$evidenceId), ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->tenantUrl($domain, 'customer/after-sales/evidence/'.$evidenceId), ['Authorization' => 'Bearer '.$otherToken])->assertNotFound();
        $payload = $this->createPayload([['order_item_id' => $item->id, 'quantity' => 1, 'replacement_variant_id' => $replacement->id]], ['evidence_ids' => [$evidenceId]]);
        $first = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $payload)->assertCreated();
        $id = $first->json('data.id');
        $first->assertJsonPath('data.status', 'pending')->assertJsonPath('data.type', 'exchange')
            ->assertJsonPath('data.items.0.replacement.id', $replacement->id)
            ->assertJsonPath('data.evidence.0.id', $evidenceId);
        $this->assertMatchesRegularExpression('/^YC-\d{5}$/', (string) $first->json('data.request_number'));
        $this->assertSame($id, $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $payload)->assertCreated()->json('data.id'));
        $conflict = $payload;
        $conflict['items'][0]['quantity'] = 2;
        $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $conflict)->assertStatus(409)->assertJsonPath('code', 'idempotency_key_conflict');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])->assertOk()
            ->assertJsonPath('data.status', 'waiting_customer_ship')->assertJsonPath('data.return_address.address', '12 Kho');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'committed' => 1, 'available' => 4]);
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'GHN', 'tracking_number' => 'GHN-RET-1'])->assertOk()
            ->assertJsonPath('data.status', 'shipping_back');
        $this->asStaff($tenant->id, ['returns.view', 'returns.process', 'returns.restock']);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/mark-received'))->assertOk()->assertJsonPath('data.status', 'waiting_inspection');
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), ['lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]]])
            ->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 4, 'available' => 4]);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/exchange/ship'), ['carrier' => 'GHN', 'tracking_number' => 'GHN-EX-1'])
            ->assertOk()->assertJsonPath('data.status', 'replacement_shipping')->assertJsonPath('data.exchange_order.exchange_number', 'DX-00001');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->assertSame(1, Order::count());
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/exchange/delivered'))->assertOk()->assertJsonPath('data.status', 'completed');
        $this->getJson($this->adminUrl('admin/after-sales/evidence/'.$evidenceId))->assertOk();
        $this->assertSame(0, OrderRefund::count());
        $this->assertDatabaseHas('inventory_movements', ['variant_id' => $replacement->id, 'action_type' => 'after_sale_exchange_ship', 'reference_id' => (string) $id]);
        $events = array_column($this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()->json('data.history'), 'event_type');
        $this->assertEmpty(array_diff(['created', 'accepted', 'return_shipment_updated', 'goods_received', 'inspection_completed', 'replacement_shipped', 'completed'], $events));
        Mail::assertQueued(AfterSaleRequestMail::class, fn (AfterSaleRequestMail $mail) => $mail->event === 'created' && $mail->recipientType === 'shop');
        Mail::assertQueued(AfterSaleRequestMail::class, fn (AfterSaleRequestMail $mail) => $mail->event === 'completed' && $mail->recipientType === 'customer');
    }

    public function test_return_refund_is_owner_only_encrypted_masked_restocks_once_and_reports_refund(): void
    {
        Mail::fake();
        Storage::fake('local');
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'refund@example.test');
        $product = Product::create(['name' => 'Quần', 'slug' => 'quan-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'QUAN-M', 100000, 5);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 3, 'price' => 100000, 'net' => 270000]], 270000);
        $item = $items[0];
        $created = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $this->refundPayload(
            [['order_item_id' => $item->id, 'quantity' => 2]],
            ['type' => 'return_refund', 'bank_account_holder' => 'NGUYEN VAN A'],
        ))->assertCreated()->assertJsonPath('data.requested_amount_dong', 180000)->assertJsonPath('data.bank_account.account_number', '0123456789');
        $id = (int) $created->json('data.id');
        $this->assertNotSame('0123456789', DB::table('after_sale_requests')->where('id', $id)->value('bank_account_number'));
        $this->assertSame('0123456789', AfterSaleRequest::query()->findOrFail($id)->bank_account_number);
        $this->asStaff($tenant->id, ['returns.view', 'returns.process', 'returns.restock']);
        $staffDetail = $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()
            ->assertJsonPath('data.bank_account.account_number', null)->assertJsonPath('data.bank_account.masked_account_number', '****6789');
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])->assertForbidden();
        $this->asMerchant($tenant->id, $owner);
        $accepted = $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])->assertOk()
            ->assertJsonPath('data.status', 'waiting_customer_ship')->assertJsonPath('data.approved_amount_dong', 180000)
            ->assertJsonPath('data.refund.status', 'approved')->assertJsonPath('data.bank_account.account_number', '0123456789');
        $refundId = (int) $accepted->json('data.refund.id');
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/approve'))->assertStatus(422)->assertJsonPath('code', 'after_sale_refund_managed');
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/reject'), ['reason' => 'Bypass'])->assertStatus(422)->assertJsonPath('code', 'after_sale_refund_managed');
        $bank = fn () => ['bank_name' => 'MB', 'bank_account_number' => '9876543210', 'bank_account_holder' => 'TRAN THI B', 'confirmed' => true];
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/bank-account', $token, $bank())->assertOk()->assertJsonPath('data.bank_account.masked_account_number', '****3210');
        $this->asMerchant($tenant->id, $owner);
        $this->assertStringNotContainsString('9876543210', json_encode($this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()->json('data.history')));
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'Viettel', 'tracking_number' => 'VTL-1'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/mark-received'))->assertOk();
        $this->asStaff($tenant->id, ['returns.view', 'returns.process']);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), ['lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]]])
            ->assertForbidden()->assertJsonPath('required_permissions.0', 'returns.restock');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), ['lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]]])
            ->assertStatus(422)->assertJsonPath('code', 'inspection_note_required');
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
            'lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]], 'inspection_note' => 'Nhận 1, thiếu 1',
        ])->assertOk()->assertJsonPath('data.status', 'waiting_refund')->assertJsonPath('data.approved_amount_dong', 90000);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 6, 'available' => 6]);
        $this->patchJson($this->adminUrl('admin/after-sales/'.$id.'/refund-amount'), ['amount_dong' => 50000, 'note' => 'Thiếu 1'])->assertOk()->assertJsonPath('data.approved_amount_dong', 50000);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))->assertOk()
            ->assertJsonPath('data.status', 'transferring')->assertJsonPath('data.transfer_instructions.transfer_content', 'HOANTIEN '.str_replace('-', '', (string) $created->json('data.request_number')));
        $this->postJson($this->adminUrl('admin/refunds/'.$refundId.'/confirm'), ['reference' => 'LEGACY-REF', 'proof_note' => 'Bypass'])->assertStatus(422)->assertJsonPath('code', 'after_sale_refund_managed');
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/bank-account', $token, $bank())->assertStatus(422)->assertJsonPath('code', 'bank_edit_locked');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/failure'), ['outcome' => 'unknown', 'reason' => 'Chưa rõ', 'confirmed' => true])
            ->assertOk()->assertJsonPath('data.reconciliation_required', true);
        $receipt = $this->post($this->adminUrl('admin/after-sales/evidence'), ['file' => UploadedFile::fake()->createWithContent('receipt.png', base64_decode(self::PNG))], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/confirm'), [
            'bank_transaction_code' => 'BANK-AS-1', 'transfer_receipt_evidence_id' => $receipt, 'confirmed' => true,
        ])->assertStatus(422)->assertJsonPath('code', 'reconciliation_required');
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/reconcile'), ['outcome' => 'failed', 'reason' => 'Chưa chuyển được'])->assertOk()
            ->assertJsonPath('data.status', 'waiting_refund')->assertJsonPath('data.reconciliation_required', false);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))->assertOk();
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/confirm'), [
            'bank_transaction_code' => 'BANK-AS-1', 'transfer_receipt_evidence_id' => $receipt, 'note' => 'Đã chuyển', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.refund.reference', 'BANK-AS-1');
        $this->assertSame('partially_refunded', $order->fresh()->financial_status);
        $this->assertDatabaseHas('order_refunds', ['id' => $refundId, 'status' => 'confirmed', 'reference' => 'BANK-AS-1', 'amount_dong' => 50000]);
        $this->getJson($this->adminUrl('admin/refunds'))->assertOk()->assertJsonPath('data.0.after_sale_request_id', $id);
        $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk()->assertJsonPath('data.refunds.0.after_sale_request_id', $id);
        $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->assertJsonPath('measures.refunded_dong', 50000)->assertJsonPath('measures.net_goods_revenue_dong', 220000);
        $this->assertSame(2, PaymentNotice::query()->where('order_id', $order->id)->where('event', 'refunded')->count());
        $this->assertEqualsCanonicalizing(['refund_requested', 'refund_approved', 'refund_confirmed'], PaymentEvent::query()->where('order_id', $order->id)->whereIn('event_type', ['refund_requested', 'refund_approved', 'refund_confirmed'])->pluck('event_type')->all());
        $this->getJson($this->adminUrl('admin/after-sales/report'))->assertOk()
            ->assertJsonPath('data.summary.refund_total_dong', 50000)->assertJsonPath('data.summary.return_quantity', 1)->assertJsonPath('data.summary.return_count', 1);
        $paymentReport = $this->getJson($this->adminUrl('admin/payment-report'))->assertOk()->assertJsonPath('data.summary.refunded_dong', 50000);
        $this->assertContains('order_refund', array_column($paymentReport->json('data.rows'), 'source'));
        $this->getJson($this->adminUrl('admin/after-sales/evidence/'.$receipt))->assertOk();
        $this->asStaff($tenant->id, ['returns.view', 'returns.process', 'returns.restock']);
        $this->getJson($this->adminUrl('admin/after-sales/evidence/'.$receipt))->assertForbidden();
        $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()
            ->assertJsonPath('data.refund.reference', null)->assertJsonCount(0, 'data.evidence');
        $this->asCustomer('get', $domain, 'customer/after-sales/'.$id, $token)->assertOk()
            ->assertJsonPath('data.refund.reference', 'BANK-AS-1');
        $this->app['auth']->forgetGuards();
        $this->get($this->tenantUrl($domain, 'customer/after-sales/evidence/'.$receipt), ['Authorization' => 'Bearer '.$token])->assertOk();
        Mail::assertQueued(AfterSaleRequestMail::class, fn (AfterSaleRequestMail $mail) => $mail->event === 'refund_confirmed' && $mail->recipientType === 'customer');
        $this->assertFalse(Mail::queued(AfterSaleRequestMail::class)->contains(fn (AfterSaleRequestMail $mail) => str_contains((string) $mail->note, '9876543210')));
    }

    public function test_refund_only_validation_duplicate_ownership_and_legacy_bypass_guards(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'abuse@example.test');
        [, $otherToken] = $this->customerToken($tenant->id, 'outsider@example.test');
        $product = Product::create(['name' => 'Giày', 'slug' => 'giay-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'GIAY-1', 100000, 10);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 2, 'price' => 100000, 'net' => 200000]], 200000);
        $item = $items[0];
        $url = 'customer/orders/'.$order->order_number.'/after-sales';
        $one = [['order_item_id' => $item->id, 'quantity' => 1]];
        $two = [['order_item_id' => $item->id, 'quantity' => 2]];
        $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($one, ['amount_mode' => 'custom', 'custom_amount_dong' => 150000]))
            ->assertStatus(422)->assertJsonPath('code', 'refund_amount_exceeds_selected_value');
        $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($one, ['reason_code' => 'other']))
            ->assertUnprocessable()->assertJsonValidationErrors(['reason_note']);
        $created = $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($two))
            ->assertCreated()->assertJsonPath('data.requested_amount_dong', 200000);
        $id = (int) $created->json('data.id');
        $this->asCustomer('get', $domain, 'customer/after-sales/'.$id, $otherToken)->assertNotFound();
        $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($one))
            ->assertStatus(422)->assertJsonPath('code', 'no_eligible_items');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), ['reason' => 'Legacy bypass', 'items' => $one, 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonPath('code', 'return_conflicts_with_after_sale');
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/refunds'), ['amount' => 1, 'reason' => 'Legacy bypass'])
            ->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/cancel', $token)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->asCustomer('get', $domain, 'customer/orders/'.$order->order_number.'/after-sales/eligibility', $token)->assertOk()
            ->assertJsonPath('data.items.0.eligible_quantity', 2)->assertJsonPath('data.order.refundable_dong', 200000);
        $second = $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($one, ['amount_mode' => 'custom', 'custom_amount_dong' => 50000]))->assertCreated();
        $secondId = (int) $second->json('data.id');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$secondId.'/decision'), ['decision' => 'accept'])->assertOk()->assertJsonPath('data.status', 'waiting_refund');
        $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($two))
            ->assertStatus(422)->assertJsonPath('code', 'quantity_exceeds_eligible');
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$secondId.'/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_not_allowed');
        $this->asMerchant($tenant->id, $owner);
        $this->getJson($this->adminUrl('admin/after-sales?status_group=closed&search='.$order->order_number))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'cancelled')->assertJsonStructure(['meta' => ['status_counts']]);
    }

    public function test_exchange_cancel_releases_hold_and_conversion_requires_customer_accept(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'convert@example.test');
        $product = Product::create(['name' => 'Vest', 'slug' => 'vest-'.Str::random(4), 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'VEST-M', 100000, 1);
        $replacement = $this->makeVariant($product, 'VEST-L', 100000, 1);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $item = $items[0];
        $payload = fn () => $this->createPayload([['order_item_id' => $item->id, 'quantity' => 1, 'replacement_variant_id' => $replacement->id]]);
        $first = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $payload())->assertCreated();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$first->json('data.id').'/decision'), ['decision' => 'accept'])->assertOk();
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'committed' => 1, 'available' => 0]);
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$first->json('data.id').'/cancel', $token)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'committed' => 0, 'available' => 1]);
        $second = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $payload())->assertCreated();
        $secondId = (int) $second->json('data.id');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$secondId.'/decision'), ['decision' => 'accept'])->assertOk();
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$secondId.'/return-shipment', $token, ['carrier' => 'GHN', 'tracking_number' => 'GHN-2'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$secondId.'/inspect'), [
            'lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => false]], 'inspection_note' => 'Sản phẩm lỗi',
        ])->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship');
        $this->postJson($this->adminUrl('admin/after-sales/'.$secondId.'/propose-conversion'), ['refund_amount_dong' => 90000, 'note' => 'Hết hàng thay thế'])
            ->assertOk()->assertJsonPath('data.conversion.status', 'pending');
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$secondId.'/conversion/respond', $token, ['accept' => true])
            ->assertOk()->assertJsonPath('data.type', 'return_refund')->assertJsonPath('data.status', 'waiting_refund')
            ->assertJsonPath('data.refund.amount_dong', 90000);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'committed' => 0, 'available' => 1]);
        $this->assertDatabaseHas('order_refunds', ['after_sale_request_id' => $secondId, 'status' => 'approved', 'amount_dong' => 90000]);
    }

    public function test_cancelled_paid_order_uses_refund_only_and_permission_boundaries(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'cancelled-paid@example.test');
        $product = Product::create(['name' => 'Mũ', 'slug' => 'mu-'.Str::random(4), 'base_price' => '60000.00']);
        $variant = $this->makeVariant($product, 'MU-1', 60000, 4);
        $order = Order::create([
            'order_number' => 'ORD-CXL-'.Str::random(5), 'customer_id' => $customer->id, 'customer_name' => 'Khách Hủy',
            'customer_phone' => '0900000002', 'customer_email' => 'buyer@example.test', 'status' => 'cancelled',
            'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', 'payment_method' => 'cod',
            'subtotal' => '120000.00', 'grand_total' => '120000.00', 'shipping_address' => ['street' => '1 A', 'city' => 'HCM'],
            'cod_collected_at' => now(), 'cod_collected_dong' => 120000, 'cod_remitted_at' => now(), 'cod_remitted_dong' => 120000, 'cod_remittance_reference' => 'REM-X',
        ]);
        $item = $order->items()->create([
            'variant_id' => $variant->id, 'product_name' => 'Mũ', 'sku' => $variant->sku,
            'price' => '60000.00', 'quantity' => 2, 'total' => '120000.00', 'line_net_dong' => 120000,
        ]);
        $url = 'customer/orders/'.$order->order_number.'/after-sales';
        $this->asCustomer('get', $domain, $url.'/eligibility', $token)->assertOk()
            ->assertJsonPath('data.mode', 'cancelled_refund')->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.eligible_types.0', 'refund_only')->assertJsonPath('data.eligible_until', null);
        $items = [['order_item_id' => $item->id, 'quantity' => 2]];
        $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($items, ['type' => 'return_refund']))
            ->assertStatus(422)->assertJsonPath('code', 'type_not_eligible');
        $created = $this->asCustomer('post', $domain, $url, $token, $this->refundPayload($items, ['reason_code' => 'missing_item']))
            ->assertCreated()->assertJsonPath('data.requested_amount_dong', 120000)->assertJsonPath('data.return_address', null);
        $this->asStaff($tenant->id, ['orders.view']);
        $this->getJson($this->adminUrl('admin/after-sales'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/after-sales/report'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/after-sales/'.$created->json('data.id')))->assertForbidden();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$created->json('data.id').'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_refund')->assertJsonPath('data.approved_amount_dong', 120000);
        foreach ([['delivered', true], ['returned', true], ['fulfilled', false], ['unfulfilled', true]] as [$fulfillment, $hasDeliveredAt]) {
            $orderNumber = 'ORD-BAD-'.Str::random(5);
            $bad = Order::create([
                'order_number' => $orderNumber, 'customer_id' => $customer->id, 'customer_name' => 'Khách Hủy Sau Giao',
                'customer_phone' => '0900000003', 'status' => 'cancelled', 'financial_status' => 'paid', 'fulfillment_status' => $fulfillment,
                'payment_method' => 'cod', 'subtotal' => '60000.00', 'grand_total' => '60000.00', 'shipping_address' => ['street' => '1 A', 'city' => 'HCM'],
                'delivered_at' => $hasDeliveredAt ? now()->subDay() : null, 'cod_collected_at' => now(), 'cod_collected_dong' => 60000,
                'cod_remitted_at' => now(), 'cod_remitted_dong' => 60000, 'cod_remittance_reference' => 'REM-BAD',
            ]);
            $badItem = $bad->items()->create(['variant_id' => $variant->id, 'product_name' => 'Mũ', 'sku' => $variant->sku, 'price' => '60000.00', 'quantity' => 1, 'total' => '60000.00', 'line_net_dong' => 60000]);
            $badUrl = 'customer/orders/'.$orderNumber.'/after-sales';
            $this->asCustomer('get', $domain, $badUrl.'/eligibility', $token)->assertOk()
                ->assertJsonPath('data.eligible', false)->assertJsonPath('data.mode', 'none')->assertJsonPath('data.blockers.0', 'cancelled_after_delivery');
            $this->asCustomer('post', $domain, $badUrl, $token, $this->refundPayload([['order_item_id' => $badItem->id, 'quantity' => 1]], ['reason_code' => 'defective']))
                ->assertStatus(422)->assertJsonPath('code', 'cancelled_after_delivery');
        }
    }
}
