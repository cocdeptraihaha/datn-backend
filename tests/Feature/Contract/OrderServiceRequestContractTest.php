<?php

namespace Tests\Feature\Contract;

use App\Models\BankHubPayment;
use App\Models\InventoryLevel;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\OrderServiceRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class OrderServiceRequestContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const ACTION_KEYS = [
        'can_cancel', 'can_request_return', 'can_request_refund', 'refundable_dong',
        'requests', 'returns', 'refunds', 'returnable_items',
    ];

    private const REQUEST_KEYS = [
        'id', 'type', 'status', 'reason', 'items', 'amount_dong', 'decision_note', 'created_at',
    ];

    public function test_actions_expose_customer_capabilities_and_scope_to_owned_order(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'actions@example.test');
        $this->addItem($this->makeOrder($customer->id, 'ORD-ACT-1'), 3);

        $response = $this->asCustomer('get', $domain, 'customer/orders/ORD-ACT-1/actions', $token)
            ->assertOk();

        $this->assertJsonKeys($response, self::ACTION_KEYS);
        $response->assertJsonPath('data.can_cancel', true)->assertJsonPath('data.can_request_return', false);
        $response->assertJsonPath('data.can_request_refund', false)->assertJsonPath('data.refundable_dong', 0);
        $response->assertJsonPath('data.requests', [])->assertJsonPath('data.returns', [])->assertJsonPath('data.refunds', []);
        $response->assertJsonPath('data.returnable_items', []);

        $this->makeOrder(null, 'ORD-ACT-OTHER');
        $this->asCustomer('get', $domain, 'customer/orders/ORD-ACT-OTHER/actions', $token)
            ->assertNotFound();
        $this->asCustomer('get', $domain, 'customer/orders/ORD-MISSING/actions', $token)
            ->assertNotFound();

    }

    public function test_customer_cancels_own_open_order_once_and_releases_stock(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'cancel@example.test');
        Location::create(['name' => 'Kho', 'code' => 'K1', 'is_default' => true]);
        $order = $this->makeOrder($customer->id, 'ORD-CAN-1');
        [, $variant] = $this->addItem($order, 3);
        $variant->update(['stock_quantity' => 5]);

        $this->asCustomer('get', $domain, 'customer/orders/ORD-CAN-1/actions', $token)
            ->assertOk()
            ->assertJsonPath('data.can_cancel', true);

        $this->asCustomer('post', $domain, 'customer/orders/ORD-CAN-1/cancel', $token)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertNotNull($order->fresh()->cancelled_at);
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);

        $this->asCustomer('post', $domain, 'customer/orders/ORD-CAN-1/cancel', $token)
            ->assertStatus(422)
            ->assertJsonPath('code', 'cancel_not_open');
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);

        $this->asCustomer('get', $domain, 'customer/orders/ORD-CAN-1/actions', $token)
            ->assertOk()
            ->assertJsonPath('data.can_cancel', false);
    }

    public function test_cancel_rejects_confirmed_shipped_and_paid_orders(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'gates@example.test');
        $this->makeOrder($customer->id, 'ORD-G-1', ['status' => 'confirmed']);
        $this->makeOrder($customer->id, 'ORD-G-2', ['fulfillment_status' => 'fulfilled']);
        $this->makeOrder($customer->id, 'ORD-G-3', ['payment_method' => 'vnpay', 'financial_status' => 'paid']);
        $this->makeOrder($customer->id, 'ORD-G-4', ['cod_collected_at' => now()]);

        $this->asCustomer('post', $domain, 'customer/orders/ORD-G-1/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_not_open');
        $this->asCustomer('post', $domain, 'customer/orders/ORD-G-2/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_after_dispatch');
        $this->asCustomer('post', $domain, 'customer/orders/ORD-G-3/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_after_payment');
        $this->asCustomer('post', $domain, 'customer/orders/ORD-G-4/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_after_payment');

        $this->assertSame('confirmed', Order::where('order_number', 'ORD-G-1')->firstOrFail()->status);
        foreach (['ORD-G-2', 'ORD-G-3', 'ORD-G-4'] as $number) {
            $this->assertSame('open', Order::where('order_number', $number)->firstOrFail()->status);
        }
    }

    public function test_return_request_validates_actual_returns_is_idempotent_and_rejects_overlap(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'return@example.test');
        $order = $this->makeOrder($customer->id, 'ORD-RET-REQ-1', [
            'status' => 'confirmed',
            'fulfillment_status' => 'delivered',
        ]);
        [$itemA] = $this->addItem($order, 5);
        [$itemB] = $this->addItem($order, 2);
        OrderReturn::create([
            'order_id' => $order->id, 'reason' => 'Đã trả trước', 'status' => 'pending',
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 2]],
        ]);

        $actions = $this->asCustomer('get', $domain, 'customer/orders/ORD-RET-REQ-1/actions', $token)
            ->assertOk();
        $actions->assertJsonPath('data.can_request_return', true)
            ->assertJsonPath('data.returnable_items', [
                ['order_item_id' => $itemA->id, 'quantity' => 3],
                ['order_item_id' => $itemB->id, 'quantity' => 2],
            ]);
        $this->assertCount(1, $actions->json('data.returns'));

        $other = $this->makeOrder($customer->id, 'ORD-RET-OTHER');
        [$otherItem] = $this->addItem($other, 1);
        $url = 'customer/orders/ORD-RET-REQ-1/requests';

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Lỗi', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 4]],
        ])->assertStatus(422)->assertJsonPath('code', 'return_exceeds_quantity');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Lỗi', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['order_item_id' => $otherItem->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_return_item');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Lỗi', 'idempotency_key' => 'not-a-uuid',
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $key1 = (string) Str::uuid();
        $payload = [
            'type' => 'return', 'reason' => 'Lỗi', 'idempotency_key' => $key1,
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 2]],
        ];
        $first = $this->asCustomer('post', $domain, $url, $token, $payload)->assertCreated();
        $this->assertJsonKeys($first, self::REQUEST_KEYS);
        $first->assertJsonPath('data.type', 'return')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items', [['order_item_id' => $itemA->id, 'quantity' => 2]])
            ->assertJsonPath('data.amount_dong', null)
            ->assertJsonPath('data.decision_note', null);
        $firstId = $first->json('data.id');

        $replay = $this->asCustomer('post', $domain, $url, $token, $payload)->assertCreated();
        $this->assertSame($firstId, $replay->json('data.id'));

        $conflict = $payload;
        $conflict['items'][0]['quantity'] = 1;
        $this->asCustomer('post', $domain, $url, $token, $conflict)
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_conflict');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Lỗi', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'pending_request_exists');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Lỗi dòng B', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['order_item_id' => $itemB->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->asCustomer('get', $domain, 'customer/orders/ORD-RET-REQ-1/actions', $token)
            ->assertOk()
            ->assertJsonPath('data.can_request_return', false);
    }

    public function test_refund_request_validates_actual_refunds_and_is_idempotent(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'refund@example.test');
        $order = $this->makePaidOrder($customer->id, 'ORD-REF-REQ-1', 100000);
        OrderRefund::create([
            'order_id' => $order->id, 'amount_dong' => 30000, 'reason' => 'Hoàn trước',
            'status' => OrderRefund::PENDING, 'reference' => 'BANK-SECRET-1', 'proof_note' => 'Internal proof note',
            'requested_by' => 99, 'approved_by' => 98, 'rejected_by' => 97,
        ]);

        $actions = $this->asCustomer('get', $domain, 'customer/orders/ORD-REF-REQ-1/actions', $token)
            ->assertOk();
        $actions->assertJsonPath('data.can_request_refund', true)
            ->assertJsonPath('data.refundable_dong', 70000);
        $this->assertCount(1, $actions->json('data.refunds'));
        $this->assertJsonKeys($actions, ['id', 'status', 'created_at', 'amount_dong'], 'data.refunds.0');
        $this->assertStringNotContainsString('BANK-SECRET-1', $actions->getContent());

        $url = 'customer/orders/ORD-REF-REQ-1/requests';
        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'refund', 'reason' => 'Hoàn tiền', 'idempotency_key' => (string) Str::uuid(),
            'amount_dong' => 70001,
        ])->assertStatus(422)->assertJsonPath('code', 'refund_exceeds_paid');

        $key = (string) Str::uuid();
        $payload = [
            'type' => 'refund', 'reason' => 'Hoàn tiền', 'idempotency_key' => $key,
            'amount_dong' => 70000,
        ];
        $first = $this->asCustomer('post', $domain, $url, $token, $payload)->assertCreated();
        $this->assertJsonKeys($first, self::REQUEST_KEYS);
        $first->assertJsonPath('data.type', 'refund')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items', null)
            ->assertJsonPath('data.amount_dong', 70000);
        $firstId = $first->json('data.id');

        $replay = $this->asCustomer('post', $domain, $url, $token, $payload)->assertCreated();
        $this->assertSame($firstId, $replay->json('data.id'));

        $conflict = $payload;
        $conflict['amount_dong'] = 60000;
        $this->asCustomer('post', $domain, $url, $token, $conflict)
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_conflict');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'refund', 'reason' => 'Thêm', 'idempotency_key' => (string) Str::uuid(),
            'amount_dong' => 1000,
        ])->assertStatus(422)->assertJsonPath('code', 'pending_request_exists');
        $this->asCustomer('get', $domain, 'customer/orders/ORD-REF-REQ-1/actions', $token)
            ->assertOk()
            ->assertJsonPath('data.can_request_refund', false);

        $this->makeOrder($customer->id, 'ORD-UNPAID-1');
        $this->asCustomer('post', $domain, 'customer/orders/ORD-UNPAID-1/requests', $token, [
            'type' => 'refund', 'reason' => 'Chưa trả', 'idempotency_key' => (string) Str::uuid(),
            'amount_dong' => 1000,
        ])->assertStatus(422)->assertJsonPath('code', 'order_not_paid');

        $this->asCustomer('post', $domain, $url, $token, [
            'type' => 'return', 'reason' => 'Thiếu key', 'items' => [['order_item_id' => 1, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
    }

    public function test_admin_lists_and_decides_requests_with_permission_guard_and_eloquent_update(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder(null, 'ORD-ADM-REQ-1');
        $first = OrderServiceRequest::create([
            'order_id' => $order->id, 'type' => 'return', 'status' => 'pending', 'reason' => 'Trả',
            'items' => [['order_item_id' => 1, 'quantity' => 1]], 'idempotency_key' => (string) Str::uuid(),
        ]);
        $second = OrderServiceRequest::create([
            'order_id' => $order->id, 'type' => 'refund', 'status' => 'pending', 'reason' => 'Hoàn',
            'amount_dong' => 50000, 'idempotency_key' => (string) Str::uuid(),
        ]);

        $list = $this->getJson($this->adminUrl('admin/orders/'.$order->id.'/requests'))->assertOk();
        $this->assertJsonListKeys($list, self::REQUEST_KEYS);
        $this->assertCount(2, $list->json('data'));
        $this->getJson($this->adminUrl('admin/orders/999999/requests'))->assertNotFound();

        $staff = User::factory()->create();
        UserTenant::create([
            'user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff',
            'permissions' => ['orders.view'],
        ]);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($staff);
        $this->getJson($this->adminUrl('admin/orders/'.$order->id.'/requests'))->assertOk();
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/requests/'.$first->id.'/decision'), [
            'status' => 'approved',
        ])->assertForbidden();

        $updated = [];
        Event::listen('eloquent.updated: '.OrderServiceRequest::class, function (OrderServiceRequest $request) use (&$updated): void {
            $updated[] = $request->status;
        });
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($owner);
        $base = 'admin/orders/'.$order->id.'/requests/';
        $this->postJson($this->adminUrl($base.$first->id.'/decision'), [
            'status' => 'pending',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $approved = $this->postJson($this->adminUrl($base.$first->id.'/decision'), [
            'status' => 'approved',
            'decision_note' => '  Đồng ý  ',
        ])->assertOk();
        $this->assertJsonKeys($approved, self::REQUEST_KEYS);
        $approved->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decision_note', 'Đồng ý');

        $rejected = $this->postJson($this->adminUrl($base.$second->id.'/decision'), [
            'status' => 'rejected',
            'decision_note' => 'Không đủ chứng từ',
        ])->assertOk();
        $rejected->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', 'Không đủ chứng từ');
        $this->assertSame(['approved', 'rejected'], $updated);
        $this->postJson($this->adminUrl($base.$first->id.'/decision'), [
            'status' => 'rejected',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_request_state');

        $otherOrder = $this->makeOrder(null, 'ORD-ADM-REQ-2');
        $this->postJson($this->adminUrl('admin/orders/'.$otherOrder->id.'/requests/'.$first->id.'/decision'), [
            'status' => 'approved',
        ])->assertNotFound();
        $this->postJson($this->adminUrl($base.'999999/decision'), ['status' => 'approved'])->assertNotFound();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => 'open',
            'financial_status' => 'pending', 'fulfillment_status' => 'unfulfilled',
        ]);
        $this->assertSame(0, OrderRefund::where('order_id', $order->id)->count());
        $this->assertSame(0, OrderReturn::where('order_id', $order->id)->count());

        $after = $this->getJson($this->adminUrl('admin/orders/'.$order->id.'/requests'))->assertOk();
        $byId = collect($after->json('data'))->keyBy('id');
        $this->assertSame('approved', $byId[$first->id]['status']);
        $this->assertSame('rejected', $byId[$second->id]['status']);
    }

    public function test_banking_cancel_releases_reservation_once_and_blocks_paid_bank_payment(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->customerToken($tenant->id, 'bank@example.test');
        $location = Location::create(['name' => 'Kho', 'code' => 'K-BANK', 'is_default' => true]);
        $order = $this->makeOrder($customer->id, 'ORD-BANK-1', ['payment_method' => 'banking']);
        [, $variant] = $this->addItem($order, 2);
        $variant->update(['stock_quantity' => 2]);
        InventoryLevel::create([
            'location_id' => $location->id, 'variant_id' => $variant->id,
            'on_hand' => 5, 'committed' => 2, 'available' => 3, 'incoming' => 0,
        ]);
        InventoryReservation::create([
            'checkout_id' => 'ORD-BANK-1', 'location_id' => $location->id, 'variant_id' => $variant->id,
            'quantity' => 2, 'status' => 'reserved', 'expires_at' => now()->addMinutes(15),
        ]);

        $this->asCustomer('post', $domain, 'customer/orders/ORD-BANK-1/cancel', $token)
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);
        $this->assertSame('released', InventoryReservation::where('checkout_id', 'ORD-BANK-1')->firstOrFail()->status);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'committed' => 0, 'available' => 5]);
        $this->asCustomer('post', $domain, 'customer/orders/ORD-BANK-1/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_not_open');
        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);

        $paid = $this->makeOrder($customer->id, 'ORD-BANK-2', ['payment_method' => 'banking']);
        BankHubPayment::create([
            'order_id' => $paid->id, 'transfer_code' => 'BH-'.uniqid(), 'token_hash' => hash('sha256', uniqid()),
            'account_xid' => (string) Str::uuid(), 'bank_bin' => '970422', 'bank_name' => 'MB',
            'account_number' => '0123456789', 'account_holder' => 'Shop', 'amount_vnd' => 100000,
            'transaction_id' => 'TX-SECRET-1', 'paid_at' => now(),
        ]);
        $this->asCustomer('post', $domain, 'customer/orders/ORD-BANK-2/cancel', $token)
            ->assertStatus(422)->assertJsonPath('code', 'cancel_after_payment');
        $this->assertSame('open', $paid->fresh()->status);
    }

    private function makeOrder(?int $customerId, string $number, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => $number, 'customer_id' => $customerId, 'customer_name' => 'Khách',
            'customer_phone' => '0900000000', 'status' => 'open', 'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled', 'payment_method' => 'cod',
            'subtotal' => 100000, 'grand_total' => 100000, 'shipping_address' => ['address' => '1 Test'],
        ], $overrides));
    }

    private function makePaidOrder(int $customerId, string $number, int $amount): Order
    {
        return $this->makeOrder($customerId, $number, [
            'status' => 'completed', 'fulfillment_status' => 'delivered', 'financial_status' => 'paid',
            'payment_method' => 'cod', 'subtotal' => $amount, 'grand_total' => $amount,
            'cod_collected_at' => now(), 'cod_collection_reference' => 'COL-'.$number, 'cod_collected_dong' => $amount,
            'cod_remitted_at' => now(), 'cod_remittance_reference' => 'REM-'.$number, 'cod_remitted_dong' => $amount,
        ]);
    }

    private function addItem(Order $order, int $quantity): array
    {
        $product = Product::create([
            'name' => 'Sản phẩm '.uniqid(), 'slug' => 'sp-'.uniqid(), 'base_price' => 100000, 'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'SKU-'.uniqid(), 'price' => 100000,
            'stock_quantity' => $quantity, 'is_active' => true,
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'variant_id' => $variant->id, 'product_name' => 'Sản phẩm',
            'sku' => $variant->sku, 'price' => 100000, 'quantity' => $quantity, 'total' => 100000 * $quantity,
        ]);

        return [$item, $variant];
    }

    private function customerToken(string $tenantId, string $email): array
    {
        [$account, $customer] = $this->createCustomerAccountFixture($email);
        $token = $account->createToken('customer-test', ['customer', 'tenant:'.$tenantId])->plainTextToken;

        return [$customer, $token];
    }

    private function asCustomer(string $method, string $domain, string $path, string $token, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $url = $this->tenantUrl($domain, $path);
        $headers = ['Authorization' => 'Bearer '.$token];

        return $method === 'get'
            ? $this->getJson($url, $headers)
            : $this->postJson($url, $data, $headers);
    }
}
