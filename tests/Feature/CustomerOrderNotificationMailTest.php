<?php

namespace Tests\Feature;

use App\Mail\OrderRefundMail;
use App\Mail\OrderServiceRequestDecisionMail;
use App\Mail\OrderStatusMail;
use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Models\Tenant;
use App\Services\Orders\OrderRefundService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TenantApiTestCase;

class CustomerOrderNotificationMailTest extends TenantApiTestCase
{
    public function test_order_status_transitions_queue_one_mail_per_actual_change_after_commit(): void
    {
        Mail::fake();
        $tenant = $this->makeTenant('mail-order-one', 'Cửa hàng Một');

        $tenant->run(function () use ($tenant): void {
            $order = $this->makeOrder('ORD-MAIL-1', [
                'customer_email' => 'buyer@example.test',
                'customer_name' => 'Khách Một',
            ]);

            Mail::assertNothingQueued();
            $order->update(['status' => 'confirmed']);
            $order->update(['status' => 'confirmed']);
            $order->update(['fulfillment_status' => 'fulfilled']);
            $order->update(['fulfillment_status' => 'fulfilled']);
            $order->update(['fulfillment_status' => 'delivered']);

            $this->assertSame(
                [OrderStatusMail::CONFIRMED, OrderStatusMail::DISPATCHED, OrderStatusMail::DELIVERED],
                Mail::queued(OrderStatusMail::class)->pluck('event')->all(),
            );
            Mail::assertQueued(OrderStatusMail::class, function (OrderStatusMail $mail) use ($tenant): bool {
                return $mail->orderNumber === 'ORD-MAIL-1'
                    && $mail->customerName === 'Khách Một'
                    && $mail->storeName === 'Cửa hàng Một'
                    && $mail->tenantId === $tenant->id
                    && $mail->afterCommit === true
                    && $mail->hasTo('buyer@example.test');
            });
            Mail::assertQueuedCount(3);
        });
    }

    public function test_cancellation_mail_is_suppressed_for_full_return_and_missing_email(): void
    {
        Mail::fake();
        $tenant = $this->makeTenant('mail-order-two', 'Cửa hàng Hai');

        $tenant->run(function (): void {
            $cancelled = $this->makeOrder('ORD-CANCEL-1', ['customer_email' => 'a@example.test']);
            $cancelled->update(['status' => 'cancelled']);
            $cancelled->update(['status' => 'cancelled']);

            $returned = $this->makeOrder('ORD-RETURN-1', [
                'customer_email' => 'b@example.test',
                'status' => 'confirmed',
                'fulfillment_status' => 'delivered',
            ]);
            $returned->update(['status' => 'cancelled', 'fulfillment_status' => 'returned']);

            $anonymous = $this->makeOrder('ORD-NOEMAIL-1', ['customer_email' => null]);
            $anonymous->update(['status' => 'confirmed']);

            Mail::assertQueuedCount(1);
            Mail::assertQueued(OrderStatusMail::class, function (OrderStatusMail $mail): bool {
                return $mail->event === OrderStatusMail::CANCELLED
                    && $mail->orderNumber === 'ORD-CANCEL-1'
                    && $mail->hasTo('a@example.test');
            });
        });
    }

    public function test_order_status_mail_is_scoped_to_the_active_tenant(): void
    {
        Mail::fake();
        $tenantA = $this->makeTenant('mail-tenant-a', 'Shop A');
        $tenantB = $this->makeTenant('mail-tenant-b', 'Shop B');

        $tenantA->run(function (): void {
            $order = $this->makeOrder('ORD-A', ['customer_email' => 'a@example.test']);
            $order->update(['status' => 'confirmed']);
        });
        $tenantB->run(function (): void {
            $order = $this->makeOrder('ORD-B', ['customer_email' => 'b@example.test']);
            $order->update(['status' => 'confirmed']);
        });

        Mail::assertQueuedCount(2);
        $mails = Mail::queued(OrderStatusMail::class);
        $mailA = $mails->firstWhere('tenantId', $tenantA->id);
        $mailB = $mails->firstWhere('tenantId', $tenantB->id);

        $this->assertNotNull($mailA);
        $this->assertNotNull($mailB);
        $this->assertSame('Shop A', $mailA->storeName);
        $this->assertTrue($mailA->hasTo('a@example.test'));
        $this->assertFalse($mailA->hasTo('b@example.test'));
        $this->assertSame('Shop B', $mailB->storeName);
        $this->assertTrue($mailB->hasTo('b@example.test'));
    }

    public function test_service_request_decisions_notify_customer_once(): void
    {
        Mail::fake();
        $tenant = $this->makeTenant('mail-request', 'Shop Yêu Cầu');

        $tenant->run(function () use ($tenant): void {
            $order = $this->makeOrder('ORD-REQ-1', [
                'customer_email' => 'req@example.test',
                'customer_name' => 'Khách Yêu Cầu',
            ]);
            $approved = OrderServiceRequest::create([
                'order_id' => $order->id,
                'type' => 'return',
                'status' => 'pending',
                'reason' => 'Sản phẩm lỗi',
                'idempotency_key' => 'REQ-A',
            ]);
            $rejected = OrderServiceRequest::create([
                'order_id' => $order->id,
                'type' => 'refund',
                'status' => 'pending',
                'reason' => 'Hoàn tiền',
                'idempotency_key' => 'REQ-B',
            ]);

            Mail::assertNothingQueued();

            $approved->update(['status' => 'approved']);
            $approved->update(['status' => 'approved']);
            $rejected->update(['status' => 'rejected']);

            Mail::assertQueuedCount(2);
            $mails = Mail::queued(OrderServiceRequestDecisionMail::class);
            $approvedMail = $mails->firstWhere('decision', 'approved');
            $rejectedMail = $mails->firstWhere('decision', 'rejected');

            $this->assertNotNull($approvedMail);
            $this->assertNotNull($rejectedMail);
            $this->assertSame('ORD-REQ-1', $approvedMail->orderNumber);
            $this->assertSame('return', $approvedMail->requestType);
            $this->assertSame('Shop Yêu Cầu', $approvedMail->storeName);
            $this->assertSame($tenant->id, $approvedMail->tenantId);
            $this->assertTrue($approvedMail->hasTo('req@example.test'));
            $this->assertSame('refund', $rejectedMail->requestType);
            $this->assertTrue($rejectedMail->afterCommit === true);
        });
    }

    public function test_refund_decisions_and_completion_notify_customer(): void
    {
        Mail::fake();
        $tenant = $this->makeTenant('mail-refund', 'Shop Hoàn Tiền');

        $tenant->run(function () use ($tenant): void {
            $order = $this->makeOrder('ORD-REFUND-1', [
                'customer_email' => 'refund@example.test',
                'customer_name' => 'Khách Hoàn Tiền',
                'financial_status' => 'paid',
                'payment_method' => 'cod',
                'cod_collected_dong' => 200000,
                'grand_total' => '200000.00',
            ]);

            $service = app(OrderRefundService::class);
            $refund = $service->requestRefund($order->id, 7, 50000, 'Hoàn một phần');
            Mail::assertNothingQueued();

            $service->approve($refund->id, 7);
            $service->confirm($refund->id, 7, 'RF-1', 'Chứng từ hoàn tiền');
            Mail::assertQueuedCount(2);

            $mails = Mail::queued(OrderRefundMail::class);
            $decision = $mails->firstWhere('stage', OrderRefundMail::STAGE_DECISION);
            $completed = $mails->firstWhere('stage', OrderRefundMail::STAGE_COMPLETED);

            $this->assertNotNull($decision);
            $this->assertNotNull($completed);
            $this->assertSame(OrderRefundMail::APPROVED, $decision->decision);
            $this->assertSame(50000, $decision->amountDong);
            $this->assertSame('ORD-REFUND-1', $decision->orderNumber);
            $this->assertSame('Shop Hoàn Tiền', $decision->storeName);
            $this->assertSame($tenant->id, $decision->tenantId);
            $this->assertTrue($decision->afterCommit === true);
            $this->assertTrue($decision->hasTo('refund@example.test'));
            $this->assertNull($completed->decision);
            $this->assertSame(50000, $completed->amountDong);
            $second = $service->requestRefund($order->id, 7, 30000, 'Hoàn lần hai');
            Mail::assertQueuedCount(2);

            $service->reject($second->id, 7, 'Không đủ chứng từ');
            Mail::assertQueuedCount(3);
            $rejected = Mail::queued(OrderRefundMail::class)->firstWhere('decision', OrderRefundMail::REJECTED);

            $this->assertNotNull($rejected);
            $this->assertSame(OrderRefundMail::STAGE_DECISION, $rejected->stage);
            $this->assertSame('Không đủ chứng từ', $rejected->rejectionReason);
            $this->assertSame(30000, $rejected->amountDong);
        });
    }

    private function makeTenant(string $id, string $storeName): Tenant
    {
        return Event::fakeFor(fn (): Tenant => TenantFactory::new()->create([
            'id' => $id,
            'store_name' => $storeName,
        ]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(string $number, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'open',
            'payment_method' => 'cod',
            'subtotal' => '100000.00',
            'grand_total' => '100000.00',
            'shipping_address' => ['address' => '1 Trần Phú'],
        ], $overrides));
    }
}
