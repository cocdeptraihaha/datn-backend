<?php

namespace Tests\Feature;

use App\Mail\AfterSaleRequestMail;
use App\Mail\OrderRefundMail;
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
use Illuminate\Support\Facades\Event;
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

    private function refundPayload(array $items, array $extra = []): array
    {
        return array_merge([
            'type' => 'refund_only', 'reason_code' => 'defective', 'items' => $items, 'amount_mode' => 'computed',
            'bank_name' => 'ACB', 'bank_account_number' => '0123456789', 'bank_account_holder' => 'A',
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ], $extra);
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

        // The first request was for two units, but only one was received and completed.
        $this->asCustomer('get', $domain, 'customer/orders/'.$order->order_number.'/after-sales/eligibility', $token)
            ->assertOk()->assertJsonPath('data.items.0.processed_quantity', 1)
            ->assertJsonPath('data.items.0.eligible_quantity', 2)
            ->assertJsonPath('data.order.refundable_dong', 220000);
        $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $this->refundPayload(
            [['order_item_id' => $item->id, 'quantity' => 2]],
            ['type' => 'return_refund', 'amount_mode' => 'custom', 'custom_amount_dong' => 180001],
        ))->assertStatus(422)->assertJsonPath('code', 'refund_amount_exceeds_selected_value');
        $next = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $this->refundPayload(
            [['order_item_id' => $item->id, 'quantity' => 2]], ['type' => 'return_refund'],
        ))->assertCreated()->assertJsonPath('data.requested_amount_dong', 180000);
        $this->asCustomer('get', $domain, 'customer/orders/'.$order->order_number.'/after-sales/eligibility', $token)
            ->assertOk()->assertJsonPath('data.items.0.processed_quantity', 1)->assertJsonPath('data.items.0.in_progress_quantity', 2)
            ->assertJsonPath('data.items.0.eligible_quantity', 0)->assertJsonPath('data.order.refundable_dong', 40000);
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.(int) $next->json('data.id').'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.approved_amount_dong', 180000);
    }

    public function test_exchange_requires_full_receipt_and_keeps_hold_until_retry(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'short-exchange@example.test');
        $product = Product::create(['name' => 'Exchange', 'slug' => 'short-exchange', 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'SHORT-M', 100000, 5);
        $replacement = $this->makeVariant($product, 'SHORT-L', 100000, 4);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 2, 'price' => 100000, 'net' => 200000]], 200000);
        $item = $items[0];
        $id = (int) $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, [
            'type' => 'exchange', 'reason_code' => 'size_mismatch',
            'items' => [['order_item_id' => $item->id, 'quantity' => 2, 'replacement_variant_id' => $replacement->id]],
            'shipping_address' => ['street' => '1 Test Street', 'city' => 'HCM'],
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])->assertOk();
        $holdKey = AfterSaleRequest::findOrFail($id)->hold_key;
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'Test', 'tracking_number' => 'SHORT-BACK'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/mark-received'))->assertOk();
        foreach ([0, 1] as $received) {
            $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
                'lines' => [['order_item_id' => $item->id, 'received_quantity' => $received, 'restock' => true]],
                'inspection_note' => 'Incomplete parcel',
            ])->assertStatus(422)->assertJsonPath('code', 'exchange_receipt_incomplete');
            $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'status' => 'waiting_inspection', 'hold_key' => $holdKey]);
            $this->assertDatabaseHas('after_sale_request_items', ['after_sale_request_id' => $id, 'received_quantity' => null]);
            $this->assertDatabaseHas('inventory_levels', ['variant_id' => $original->id, 'on_hand' => 5]);
            $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 2, 'available' => 2]);
        }
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
            'lines' => [['order_item_id' => $item->id, 'received_quantity' => 2, 'restock' => true]],
        ])->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $original->id, 'on_hand' => 7]);

        // Simulate a legacy inconsistent inspected request; only the fixture is changed.
        foreach ([null, 0, 1] as $legacyReceived) {
            DB::table('after_sale_request_items')->where('after_sale_request_id', $id)->update(['received_quantity' => $legacyReceived]);
            $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/exchange/ship'), ['carrier' => 'Test', 'tracking_number' => 'SHORT-OUT'])
                ->assertStatus(422)->assertJsonPath('code', 'exchange_receipt_incomplete');
            $this->assertDatabaseMissing('after_sale_exchange_orders', ['after_sale_request_id' => $id]);
            $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 2, 'available' => 2]);
        }
        DB::table('after_sale_request_items')->where('after_sale_request_id', $id)->update(['received_quantity' => 2]);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/exchange/ship'), ['carrier' => 'Test', 'tracking_number' => 'SHORT-OUT'])
            ->assertOk()->assertJsonPath('data.status', 'replacement_shipping');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 2, 'committed' => 0, 'available' => 2]);
        $this->assertDatabaseHas('after_sale_exchange_orders', ['after_sale_request_id' => $id, 'original_order_id' => $order->id]);
    }

    public function test_missing_return_address_blocks_acceptance_but_not_refund_only(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'missing-address@example.test');
        $product = Product::create(['name' => 'Return', 'slug' => 'missing-address', 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'ADDRESS-M', 100000, 5);
        $replacement = $this->makeVariant($product, 'ADDRESS-L', 100000, 4);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 3, 'price' => 100000, 'net' => 300000]], 300000);
        $line = ['order_item_id' => $items[0]->id, 'quantity' => 1];
        $exchangeId = (int) $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, [
            'type' => 'exchange', 'reason_code' => 'size_mismatch',
            'items' => [array_merge($line, ['replacement_variant_id' => $replacement->id])],
            'shipping_address' => ['street' => '1 Test Street', 'city' => 'HCM'],
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $returnId = (int) $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token,
            $this->refundPayload([$line], ['type' => 'return_refund']))->assertCreated()->json('data.id');
        $refundOnlyId = (int) $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token,
            $this->refundPayload([$line]))->assertCreated()->json('data.id');
        Location::where('code', 'default')->update(['address' => '  ']);
        $this->asMerchant($tenant->id, $owner);
        foreach ([$exchangeId, $returnId] as $id) {
            $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
                ->assertStatus(422)->assertJsonPath('code', 'return_address_missing');
            $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'status' => 'pending', 'hold_key' => null, 'refund_id' => null]);
        }
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->assertDatabaseCount('order_refunds', 0);
        $this->postJson($this->adminUrl('admin/after-sales/'.$refundOnlyId.'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_refund');
        Location::where('code', 'default')->update(['address' => '12 Warehouse Road']);
        foreach ([$exchangeId, $returnId] as $id) {
            $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
                ->assertOk()->assertJsonPath('data.status', 'waiting_customer_ship')->assertJsonPath('data.return_address.address', '12 Warehouse Road');
        }
    }

    public function test_refund_only_validation_duplicate_ownership_and_legacy_bypass_guards(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'abuse@example.test');
        [$otherCustomer, $otherToken] = $this->customerToken($tenant->id, 'outsider@example.test');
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

        [$otherOrder] = $this->deliveredOrder($otherCustomer->id, [['variant' => $variant, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $this->asCustomer('get', $domain, 'customer/after-sales', $token)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->asCustomer('get', $domain, 'customer/after-sales?order_number='.$order->order_number, $token)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);

        foreach (['ORD-NOT-FOUND', $otherOrder->order_number, '0'] as $unmatchedNumber) {
            $this->asCustomer('get', $domain, 'customer/after-sales?order_number='.$unmatchedNumber, $token)
                ->assertOk()->assertJsonCount(0, 'data')
                ->assertJsonPath('meta.total', 0)->assertJsonPath('meta.status_counts.all', 0);
        }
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

    public function test_exchange_conversion_releases_replacement_and_requests_recipient_once(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        $email = 'exchange-buyer@example.test';
        [$customer, $token] = $this->customerToken($tenant->id, $email);
        $product = Product::create(['name' => 'Exchange product', 'slug' => 'exchange-'.Str::random(4), 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'EXCHANGE-M', 100000, 5);
        $replacement = $this->makeVariant($product, 'EXCHANGE-L', 100000, 4);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $order->update(['customer_email' => $email]);
        $item = $items[0];
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => 'completed', 'financial_status' => 'paid',
            'fulfillment_status' => 'delivered', 'payment_method' => 'cod',
            'cod_collected_dong' => 100000, 'cod_remitted_dong' => 100000,
        ]);

        $created = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, [
            'type' => 'exchange', 'reason_code' => 'size_mismatch',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1, 'replacement_variant_id' => $replacement->id]],
            'shipping_address' => ['street' => '1 Test Street', 'city' => 'HCM'],
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.type', 'exchange')->assertJsonPath('data.status', 'pending');
        $id = (int) $created->json('data.id');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_customer_ship');
        $holdKey = AfterSaleRequest::query()->findOrFail($id)->hold_key;
        $this->assertNotNull($holdKey);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 1, 'available' => 3]);
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'Test', 'tracking_number' => 'RETURN-1'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/mark-received'))->assertOk();
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
            'lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]],
        ])->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship')
            ->assertJsonPath('data.items.0.received_quantity', 1)->assertJsonPath('data.items.0.restocked_quantity', 1)
            ->assertJsonPath('data.conversion_max_refund_dong', 100000);
        $this->asCustomer('get', $domain, 'customer/after-sales/'.$id, $token)
            ->assertOk()->assertJsonPath('data.conversion_max_refund_dong', null);
        $this->asStaff($tenant->id, ['returns.view', 'returns.process']);
        $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()->assertJsonPath('data.conversion_max_refund_dong', null);
        $this->asMerchant($tenant->id, $owner);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $original->id, 'on_hand' => 6, 'committed' => 0, 'available' => 6]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 1, 'available' => 3]);

        // Proposals cannot exceed either the value of goods received or the payment limit.
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/propose-conversion'), [
            'refund_amount_dong' => 100001, 'note' => 'Invalid proposal above the paid amount',
        ])->assertStatus(422)->assertJsonPath('code', 'refund_amount_exceeds_selected_value');
        $this->assertSame(0, OrderRefund::query()->where('after_sale_request_id', $id)->count());

        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/propose-conversion'), [
            'refund_amount_dong' => 100000, 'note' => 'Replacement no longer suitable',
        ])->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship');
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'conversion_status' => 'pending', 'conversion_proposed_amount_dong' => 100000]);
        $this->assertSame(0, OrderRefund::query()->where('after_sale_request_id', $id)->count());
        Mail::assertNotQueued(OrderRefundMail::class);

        // A customer can reject the proposed conversion and retain the original exchange.
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/conversion/respond', $token, ['accept' => false])
            ->assertOk()->assertJsonPath('data.type', 'exchange')->assertJsonPath('data.status', 'waiting_replacement_ship');
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'conversion_status' => 'rejected', 'hold_key' => $holdKey]);
        $this->asMerchant($tenant->id, $owner);
        $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()->assertJsonPath('data.conversion_max_refund_dong', 100000);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 1, 'available' => 3]);
        $this->assertDatabaseHas('inventory_reservations', ['checkout_id' => $holdKey, 'status' => 'reserved']);
        $this->assertSame(0, OrderRefund::query()->where('after_sale_request_id', $id)->count());
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/conversion/respond', $token, ['accept' => true])
            ->assertStatus(422)->assertJsonPath('code', 'no_pending_conversion');

        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/propose-conversion'), [
            'refund_amount_dong' => 100000, 'note' => 'Buyer requested reconsideration',
        ])->assertOk();
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/propose-conversion'), [
            'refund_amount_dong' => 100000,
        ])->assertStatus(409)->assertJsonPath('code', 'conversion_pending');

        // Fail once after the inventory release and refund approval writes, before acceptance finishes.
        $failOnce = true;
        Event::listen('eloquent.updated: '.AfterSaleRequest::class, function (AfterSaleRequest $updated) use ($id, &$failOnce): void {
            if ($failOnce && (int) $updated->id === $id && $updated->status === AfterSaleRequest::STATUS_WAITING_REFUND) {
                $failOnce = false;
                throw new \RuntimeException('Synthetic transactional failure');
            }
        });
        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/conversion/respond', $token, ['accept' => true])
            ->assertStatus(500);
        $this->assertFalse($failOnce);
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'type' => 'exchange', 'status' => 'waiting_replacement_ship', 'conversion_status' => 'pending', 'refund_id' => null, 'hold_key' => $holdKey]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 1, 'available' => 3]);
        $this->assertDatabaseHas('inventory_reservations', ['checkout_id' => $holdKey, 'status' => 'reserved']);
        $this->assertSame(0, OrderRefund::query()->where('after_sale_request_id', $id)->count());
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_approved']);
        Mail::assertNotQueued(OrderRefundMail::class);

        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/conversion/respond', $token, ['accept' => true])
            ->assertOk()->assertJsonPath('data.type', 'return_refund')->assertJsonPath('data.status', 'waiting_refund')
            ->assertJsonPath('data.approved_amount_dong', 100000)->assertJsonPath('data.bank_account', null);
        $refund = OrderRefund::query()->where('after_sale_request_id', $id)->sole();
        $this->assertSame(OrderRefund::APPROVED, $refund->status);
        $this->assertSame(100000, (int) $refund->amount_dong);
        $this->assertNull($refund->confirmed_at);
        $this->assertNull($refund->reference);
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'refund_id' => $refund->id, 'conversion_status' => 'accepted', 'hold_key' => null]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'financial_status' => 'paid', 'cod_collected_dong' => 100000, 'cod_remitted_dong' => 100000]);
        $approvalEvent = PaymentEvent::query()->where('order_id', $order->id)->where('event_type', 'refund_approved')->sole();
        $this->assertSame(100000, $approvalEvent->amount_dong);
        $this->assertSame('exchange', $approvalEvent->meta['converted_from']);
        $this->assertSame((int) $refund->id, $approvalEvent->meta['refund_id']);
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_confirmed']);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->assertDatabaseHas('inventory_reservations', ['checkout_id' => $holdKey, 'status' => 'released']);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $original->id, 'on_hand' => 6, 'committed' => 0, 'available' => 6]);
        Mail::assertQueued(OrderRefundMail::class, 1);
        Mail::assertQueued(OrderRefundMail::class, function (OrderRefundMail $mail) use ($domain, $order, $email): bool {
            return $mail->stage === OrderRefundMail::STAGE_REQUEST_BANK_INFO
                && $mail->hasTo($email)
                && $mail->orderNumber === $order->order_number
                && $mail->amountDong === 100000
                && parse_url((string) $mail->orderUrl, PHP_URL_HOST) === $domain
                && parse_url((string) $mail->orderUrl, PHP_URL_PATH) === '/refund/recipient'
                && preg_match('/^token=[0-9a-f]{64}$/', (string) parse_url((string) $mail->orderUrl, PHP_URL_FRAGMENT)) === 1;
        });

        $this->asCustomer('post', $domain, 'customer/after-sales/'.$id.'/conversion/respond', $token, ['accept' => true])
            ->assertStatus(422)->assertJsonPath('code', 'no_pending_conversion');
        $this->assertSame(1, OrderRefund::query()->where('after_sale_request_id', $id)->count());
        $this->assertSame(1, PaymentEvent::query()->where('order_id', $order->id)->where('event_type', 'refund_approved')->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_confirmed']);
        Mail::assertQueued(OrderRefundMail::class, 1);
        $this->asMerchant($tenant->id, $owner);
        $ownerDetail = $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()
            ->assertJsonPath('data.conversion_max_refund_dong', null)->assertJsonPath('data.refund.can_resend_recipient_link', true);
        $this->assertNotContains('adjust_refund_amount', $ownerDetail->json('data.allowed_actions'));
        $this->patchJson($this->adminUrl('admin/after-sales/'.$id.'/refund-amount'), ['amount_dong' => 40000, 'note' => 'Lower after customer consent'])
            ->assertStatus(422)->assertJsonPath('code', 'refund_amount_locked');
        $this->patchJson($this->adminUrl('admin/after-sales/'.$id.'/refund-amount'), ['amount_dong' => 100000])
            ->assertOk()->assertJsonPath('data.approved_amount_dong', 100000);
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'conversion_status' => 'accepted', 'conversion_proposed_amount_dong' => 100000, 'approved_amount_dong' => 100000]);
        $this->assertDatabaseHas('order_refunds', ['id' => $refund->id, 'amount_dong' => 100000, 'status' => 'approved', 'confirmed_at' => null]);
        $this->assertDatabaseHas('payment_events', ['id' => $approvalEvent->id, 'order_id' => $order->id, 'event_type' => 'refund_approved', 'amount_dong' => 100000]);
        $this->assertDatabaseMissing('after_sale_request_events', ['after_sale_request_id' => $id, 'event_type' => 'refund_amount_adjusted']);
        Mail::assertQueued(OrderRefundMail::class, 1);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))
            ->assertStatus(422)->assertJsonPath('code', 'bank_account_missing');

        $mail = Mail::queued(OrderRefundMail::class)->sole();
        parse_str((string) parse_url((string) $mail->orderUrl, PHP_URL_FRAGMENT), $link);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson($this->tenantUrl($domain, 'refund-recipient-links/submit'), [
            'token' => $link['token'], 'bank_name' => 'ACB', 'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TEST BUYER', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.submitted', true);
        $this->assertSame('1234567890', AfterSaleRequest::query()->findOrFail($id)->bank_account_number);
        $this->assertNotSame('1234567890', DB::table('after_sale_requests')->where('id', $id)->value('bank_account_number'));
        $this->asMerchant($tenant->id, $owner);
        $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()->assertJsonPath('data.refund.can_resend_recipient_link', false);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))
            ->assertOk()->assertJsonPath('data.status', 'transferring');
        $this->assertDatabaseHas('order_refunds', ['id' => $refund->id, 'status' => 'approved', 'amount_dong' => 100000, 'reference' => null, 'confirmed_at' => null]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'financial_status' => 'paid', 'cod_collected_dong' => 100000, 'cod_remitted_dong' => 100000]);
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_confirmed']);
    }

    public function test_refund_only_allows_deferred_but_not_partial_bank_account(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        $email = 'deferred-refund@example.test';
        [$customer, $token] = $this->customerToken($tenant->id, $email);
        $product = Product::create(['name' => 'Deferred refund product', 'slug' => 'defer-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'DEFER-1', 100000, 5);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $order->update(['customer_email' => $email]);
        $url = 'customer/orders/'.$order->order_number.'/after-sales';
        $payload = $this->refundPayload([['order_item_id' => $items[0]->id, 'quantity' => 1]]);
        unset($payload['bank_name'], $payload['bank_account_number'], $payload['bank_account_holder']);
        $this->asCustomer('post', $domain, $url, $token, array_merge($payload, ['bank_name' => 'ACB']))
            ->assertUnprocessable()->assertJsonValidationErrors(['bank_account_number', 'bank_account_holder']);
        $created = $this->asCustomer('post', $domain, $url, $token, $payload)
            ->assertCreated()->assertJsonPath('data.bank_account', null);
        $id = (int) $created->json('data.id');
        Mail::assertNotQueued(OrderRefundMail::class);

        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_refund');
        Mail::assertQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo($email)
            && parse_url((string) $mail->orderUrl, PHP_URL_HOST) === $domain);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))
            ->assertStatus(422)->assertJsonPath('code', 'bank_account_missing');
    }

    public function test_deferred_return_refund_requests_bank_account_only_after_inspection(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        $email = 'return-later@example.test';
        [$customer, $token] = $this->customerToken($tenant->id, $email);
        $product = Product::create(['name' => 'Return later product', 'slug' => 'return-later-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'RETURN-LATER-1', 100000, 5);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $order->update(['customer_email' => $email]);
        $item = $items[0];
        $payload = $this->refundPayload([['order_item_id' => $item->id, 'quantity' => 1]], ['type' => 'return_refund']);
        unset($payload['bank_name'], $payload['bank_account_number'], $payload['bank_account_holder']);
        $created = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, $payload)
            ->assertCreated()->assertJsonPath('data.bank_account', null);
        $id = (int) $created->json('data.id');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_customer_ship');
        Mail::assertNotQueued(OrderRefundMail::class);
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'Test', 'tracking_number' => 'RETURN-LATER'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/mark-received'))->assertOk();
        Mail::assertNotQueued(OrderRefundMail::class);

        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
            'lines' => [['order_item_id' => $item->id, 'received_quantity' => 1, 'restock' => true]],
        ])->assertOk()->assertJsonPath('data.status', 'waiting_refund');
        Mail::assertQueued(OrderRefundMail::class, 1);
        Mail::assertQueued(OrderRefundMail::class, fn (OrderRefundMail $mail) => $mail->hasTo($email)
            && $mail->amountDong === 100000 && parse_url((string) $mail->orderUrl, PHP_URL_HOST) === $domain);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/refund/start'))
            ->assertStatus(422)->assertJsonPath('code', 'bank_account_missing');
    }

    public function test_confirmed_full_refund_blocks_new_exchange_and_pending_approval_despite_legacy_paid_status(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'settled-exchange@example.test');
        $product = Product::create(['name' => 'Settled exchange fixture', 'slug' => 'settled-exchange-'.Str::random(4), 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'SETTLED-M', 100000, 5);
        $replacement = $this->makeVariant($product, 'SETTLED-L', 100000, 4);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        // Older accounting records can disagree with the denormalized order status.
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 20000, 'reason' => 'Existing partial settlement', 'status' => OrderRefund::CONFIRMED, 'confirmed_at' => now(), 'requested_by' => $owner->id]);
        $url = 'customer/orders/'.$order->order_number.'/after-sales';
        $this->asCustomer('get', $domain, $url.'/eligibility', $token)->assertOk()
            ->assertJsonPath('data.eligible', true)->assertJsonPath('data.order.refundable_dong', 80000);
        $payload = [
            'type' => 'exchange', 'reason_code' => 'size_mismatch',
            'items' => [['order_item_id' => $items[0]->id, 'quantity' => 1, 'replacement_variant_id' => $replacement->id]],
            'shipping_address' => ['street' => '1 Test Street', 'city' => 'HCM'],
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ];
        $created = $this->asCustomer('post', $domain, $url, $token, $payload)->assertCreated();
        $id = (int) $created->json('data.id');

        // Simulate legacy full settlement recorded while the request was pending.
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 80000, 'reason' => 'Remaining legacy settlement', 'status' => OrderRefund::CONFIRMED, 'confirmed_at' => now(), 'requested_by' => $owner->id]);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $eligibility = $this->asCustomer('get', $domain, $url.'/eligibility', $token)->assertOk()
            ->assertJsonPath('data.eligible', false)->assertJsonPath('data.order.refunded_dong', 100000)
            ->assertJsonPath('data.order.refundable_dong', 0);
        $this->assertContains('no_refundable_amount', $eligibility->json('data.blockers'));
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->asCustomer('post', $domain, $url, $token, $payload)->assertStatus(422);
        $this->assertSame(1, AfterSaleRequest::query()->where('order_id', $order->id)->count());

        $this->asMerchant($tenant->id, $owner);
        $detail = $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk();
        $this->assertNotContains('accept', $detail->json('data.allowed_actions'));
        $this->assertContains('reject', $detail->json('data.allowed_actions'));
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
            ->assertStatus(422)->assertJsonPath('code', 'no_refundable_amount');
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'status' => 'pending', 'hold_key' => null]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 0, 'available' => 4]);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'reject', 'note' => 'Order already fully refunded'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        // The previously reserved quantity is no longer a blocker, but monetary exhaustion still is.
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->asCustomer('post', $domain, $url, $token, $payload)
            ->assertStatus(422)->assertJsonPath('code', 'no_refundable_amount');
        $this->assertSame(1, AfterSaleRequest::query()->where('order_id', $order->id)->count());
    }

    public function test_partial_refund_allows_exchange_approval_but_legacy_full_settlement_blocks_replacement_shipment(): void
    {
        Mail::fake();
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'shipment-settlement@example.test');
        $product = Product::create(['name' => 'Shipment settlement fixture', 'slug' => 'shipment-settlement-'.Str::random(4), 'base_price' => '100000.00']);
        $original = $this->makeVariant($product, 'SHIP-SETTLED-M', 100000, 5);
        $replacement = $this->makeVariant($product, 'SHIP-SETTLED-L', 100000, 4);
        [$order, $items] = $this->deliveredOrder($customer->id, [['variant' => $original, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 20000, 'reason' => 'Existing partial settlement', 'status' => OrderRefund::CONFIRMED, 'confirmed_at' => now(), 'requested_by' => $owner->id]);
        $created = $this->asCustomer('post', $domain, 'customer/orders/'.$order->order_number.'/after-sales', $token, [
            'type' => 'exchange', 'reason_code' => 'size_mismatch',
            'items' => [['order_item_id' => $items[0]->id, 'quantity' => 1, 'replacement_variant_id' => $replacement->id]],
            'shipping_address' => ['street' => '1 Test Street', 'city' => 'HCM'],
            'confirmed_responsibility' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $id = (int) $created->json('data.id');
        $this->asMerchant($tenant->id, $owner);
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/decision'), ['decision' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_customer_ship');
        $holdKey = AfterSaleRequest::query()->findOrFail($id)->hold_key;
        $this->assertNotNull($holdKey);
        $this->asCustomer('patch', $domain, 'customer/after-sales/'.$id.'/return-shipment', $token, ['carrier' => 'Test', 'tracking_number' => 'SHIP-SETTLED'])->assertOk();
        $this->asMerchant($tenant->id, $owner);
        $inspected = $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/inspect'), [
            'lines' => [['order_item_id' => $items[0]->id, 'received_quantity' => 1, 'restock' => true]],
        ])->assertOk()->assertJsonPath('data.status', 'waiting_replacement_ship')
            ->assertJsonPath('data.conversion_max_refund_dong', 80000);
        $this->assertContains('ship_replacement', $inspected->json('data.allowed_actions'));
        $this->assertContains('propose_conversion', $inspected->json('data.allowed_actions'));
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 80000, 'reason' => 'Remaining legacy settlement', 'status' => OrderRefund::CONFIRMED, 'confirmed_at' => now(), 'requested_by' => $owner->id]);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $detail = $this->getJson($this->adminUrl('admin/after-sales/'.$id))->assertOk()
            ->assertJsonPath('data.conversion_max_refund_dong', null);
        $this->assertNotContains('ship_replacement', $detail->json('data.allowed_actions'));
        $this->assertNotContains('propose_conversion', $detail->json('data.allowed_actions'));
        $this->postJson($this->adminUrl('admin/after-sales/'.$id.'/exchange/ship'), ['carrier' => 'Test', 'tracking_number' => 'NO-SHIP'])
            ->assertStatus(422)->assertJsonPath('code', 'no_refundable_amount');
        $this->assertDatabaseHas('after_sale_requests', ['id' => $id, 'type' => 'exchange', 'status' => 'waiting_replacement_ship', 'hold_key' => $holdKey]);
        $this->assertDatabaseHas('inventory_reservations', ['checkout_id' => $holdKey, 'status' => 'reserved']);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $replacement->id, 'on_hand' => 4, 'committed' => 1, 'available' => 3]);
        $this->assertSame(2, OrderRefund::query()->where('order_id', $order->id)->count());
        Mail::assertNotQueued(OrderRefundMail::class);
    }

    public function test_order_status_update_cannot_mark_cod_refunded_without_confirmed_refund(): void
    {
        Mail::fake();
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        [$customer] = $this->customerToken($tenant->id, 'manual-cod-status@example.test');
        $product = Product::create(['name' => 'COD status fixture', 'slug' => 'cod-status-'.Str::random(4), 'base_price' => '100000.00']);
        $variant = $this->makeVariant($product, 'COD-STATUS', 100000, 3);
        [$order] = $this->deliveredOrder($customer->id, [['variant' => $variant, 'quantity' => 1, 'price' => 100000, 'net' => 100000]], 100000);
        $url = $this->adminUrl('admin/orders/'.$order->id.'/status');
        $this->asStaff($tenant->id, ['orders.update_status']);

        foreach (['refunded', 'partially_refunded'] as $status) {
            $this->putJson($url, ['financial_status' => $status])->assertStatus(422)
                ->assertJsonPath('code', 'refund_requires_evidence');
        }

        $this->asMerchant($tenant->id, $owner);
        $this->putJson($url, ['financial_status' => 'refunded'])->assertStatus(422)
            ->assertJsonPath('code', 'refund_requires_evidence');
        $this->putJson($url, ['financial_status' => 'paid'])->assertOk()
            ->assertJsonPath('data.financial_status', 'paid');
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_confirmed']);
    }
}
