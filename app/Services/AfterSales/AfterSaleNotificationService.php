<?php

namespace App\Services\AfterSales;

use App\Mail\AfterSaleRequestMail;
use App\Models\AfterSaleRequest;
use App\Models\AfterSaleRequestEvent;
use App\Models\OrderRefund;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Orders\RefundRecipientLinkService;
use Illuminate\Support\Facades\Mail;

class AfterSaleNotificationService
{
    /** @var array<string, array<int, string>> */
    private const RECIPIENTS = [
        'created' => ['customer', 'shop'],
        'approved' => ['customer'],
        'rejected' => ['customer'],
        'cancelled' => ['shop'],
        'bank_account_updated' => ['shop'],
        'return_shipment_updated' => ['shop'],
        'goods_received' => ['customer'],
        'waiting_refund' => ['shop'],
        'replacement_shipped' => ['customer'],
        'refund_confirmed' => ['customer'],
        'completed' => ['customer', 'shop'],
        'conversion_proposed' => ['customer'],
        'conversion_rejected' => ['shop'],
    ];

    public function recordEvent(
        AfterSaleRequest $request,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        string $actorType,
        ?int $actorId = null,
        ?string $note = null,
        ?array $meta = null,
    ): AfterSaleRequestEvent {
        return AfterSaleRequestEvent::create([
            'after_sale_request_id' => $request->id,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'note' => $note,
            'meta' => $meta,
        ]);
    }

    public function notify(AfterSaleRequest $request, string $event, ?string $note = null): void
    {
        $recipients = self::RECIPIENTS[$event] ?? [];

        if ($recipients === []) {
            return;
        }

        $tenantId = (string) (tenant('id') ?? '');

        if ($tenantId === '') {
            return;
        }

        $order = $request->relationLoaded('order') ? $request->order : $request->order()->first();

        if ($order === null) {
            return;
        }

        if ($event === 'waiting_refund'
            && $request->status === AfterSaleRequest::STATUS_WAITING_REFUND
            && $request->isRefundType()
            && $request->refund_id !== null
            && (blank($request->bank_name) || blank($request->bank_account_number) || blank($request->bank_account_holder))) {
            $refund = OrderRefund::query()->find($request->refund_id);

            if ($refund !== null && $refund->status === OrderRefund::APPROVED) {
                app(RefundRecipientLinkService::class)->issueAndQueue($refund);
            }
        }

        $storeName = (string) (tenant('store_name') ?? $tenantId);
        $amount = (int) ($request->approved_amount_dong ?? $request->requested_amount_dong ?? 0);

        foreach ($recipients as $recipient) {
            $email = $recipient === 'customer'
                ? trim((string) $order->customer_email)
                : $this->shopOwnerEmail($tenantId);

            if ($email === '') {
                continue;
            }

            Mail::to($email)->queue(new AfterSaleRequestMail(
                requestNumber: (string) $request->request_number,
                orderNumber: (string) $order->order_number,
                event: $event,
                recipientType: $recipient,
                requestType: (string) $request->type,
                status: (string) $request->status,
                amountDong: $amount,
                customerName: (string) $order->customer_name,
                storeName: $storeName,
                tenantId: $tenantId,
                note: $note,
            ));
        }
    }

    private function shopOwnerEmail(string $tenantId): string
    {
        $ownerId = UserTenant::query()
            ->where('tenant_id', $tenantId)
            ->where('role', 'owner')
            ->orderBy('id')
            ->value('user_id');

        if ($ownerId === null) {
            return '';
        }

        return trim((string) (User::query()->whereKey($ownerId)->value('email') ?? ''));
    }
}
