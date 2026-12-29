<?php

namespace App\Services\AfterSales;

use App\Models\AfterSaleEvidence;
use App\Models\AfterSaleRequest;
use App\Models\AfterSaleRequestEvent;
use App\Models\AfterSaleRequestItem;
use App\Models\OrderRefund;

class AfterSalePresenter
{
    public function __construct(
        private readonly AfterSaleEvidenceService $evidence,
        private readonly AfterSaleAccountingService $accounting,
    ) {}

    /**
     * @param  array{type?:string, customer_id?:int|null, role?:string|null, user_id?:int|null, permissions?:array<int,string>}  $viewer
     * @return array<string, mixed>
     */
    public function present(AfterSaleRequest $request, array $viewer): array
    {
        $request->loadMissing(['order', 'items', 'evidence', 'events', 'refund', 'exchangeOrder']);

        $isCustomer = ($viewer['type'] ?? '') === 'customer';
        $role = (string) ($viewer['role'] ?? '');
        $permissions = (array) ($viewer['permissions'] ?? []);
        $isOwner = ! $isCustomer && $role === 'owner';
        $canSeeFullBank = $isCustomer || $isOwner;
        $canSeeRefundDetail = $isCustomer || $isOwner;

        $bank = $this->bankAccount($request, $canSeeFullBank);
        $evidence = $request->evidence
            ->filter(fn (AfterSaleEvidence $item): bool => $canSeeFullBank || $item->kind !== AfterSaleEvidence::KIND_REFUND_RECEIPT)
            ->values()
            ->map(fn (AfterSaleEvidence $item): array => $this->evidence->present($item, $isCustomer ? 'customer' : 'admin'))
            ->all();

        $refund = null;

        if ($request->refund !== null) {
            $refund = [
                'id' => (int) $request->refund->id,
                'status' => (string) $request->refund->status,
                'amount_dong' => (int) $request->refund->amount_dong,
                'is_sandbox' => (bool) $request->refund->is_sandbox,
                'reference' => $canSeeRefundDetail ? $request->refund->reference : null,
                'proof_note' => $canSeeRefundDetail ? $request->refund->proof_note : null,
                'confirmed_at' => $request->refund->confirmed_at?->toIso8601String(),
                'can_resend_recipient_link' => $isOwner
                    && $request->isRefundType()
                    && $request->status === AfterSaleRequest::STATUS_WAITING_REFUND
                    && $request->refund->status === OrderRefund::APPROVED
                    && (int) $request->refund->after_sale_request_id === (int) $request->id
                    && (int) $request->refund->order_id === (int) $request->order_id
                    && (int) $request->refund->amount_dong > 0
                    && blank($request->bank_account_number),
            ];
        }

        $exchangeOrder = null;

        if ($request->exchangeOrder !== null) {
            $exchangeOrder = [
                'id' => (int) $request->exchangeOrder->id,
                'exchange_number' => (string) $request->exchangeOrder->exchange_number,
                'status' => (string) $request->exchangeOrder->status,
                'carrier' => $request->exchangeOrder->carrier,
                'tracking_number' => $request->exchangeOrder->tracking_number,
                'shipping_address' => $request->exchangeOrder->shipping_address,
                'items' => $request->exchangeOrder->items,
                'shipped_at' => $request->exchangeOrder->shipped_at?->toIso8601String(),
                'delivered_at' => $request->exchangeOrder->delivered_at?->toIso8601String(),
            ];
        }

        $conversion = $request->conversion_status === null ? null : [
            'status' => (string) $request->conversion_status,
            'proposed_amount_dong' => (int) $request->conversion_proposed_amount_dong,
            'note' => $request->conversion_note,
            'proposed_at' => $request->conversion_proposed_at?->toIso8601String(),
            'responded_at' => $request->conversion_responded_at?->toIso8601String(),
        ];

        $transferInstructions = null;

        if ($isOwner
            && $request->isRefundType()
            && in_array($request->status, [AfterSaleRequest::STATUS_WAITING_REFUND, AfterSaleRequest::STATUS_TRANSFERRING], true)
            && (int) $request->approved_amount_dong > 0
            && filled($request->bank_account_number)
            && filled($request->bank_account_holder)) {
            $transferInstructions = [
                'bank_name' => (string) $request->bank_name,
                'account_number' => (string) $request->bank_account_number,
                'account_holder' => (string) $request->bank_account_holder,
                'amount_dong' => (int) $request->approved_amount_dong,
                'transfer_content' => 'HOANTIEN '.str_replace('-', '', (string) $request->request_number),
            ];
        }

        $items = $request->items->map(function (AfterSaleRequestItem $item): array {
            $snapshot = $item->replacement_snapshot;

            return [
                'id' => (int) $item->id,
                'order_item_id' => (int) $item->order_item_id,
                'variant_id' => $item->variant_id,
                'product_name' => (string) $item->product_name,
                'variant_title' => $item->variant_title,
                'sku' => (string) $item->sku,
                'quantity' => (int) $item->quantity,
                'line_paid_dong' => (int) $item->line_paid_dong,
                'replacement_variant_id' => $item->replacement_variant_id,
                'replacement' => $snapshot === null ? null : [
                    'id' => (int) ($snapshot['id'] ?? 0),
                    'sku' => (string) ($snapshot['sku'] ?? ''),
                    'title' => $snapshot['title'] ?? null,
                    'price_dong' => (int) ($snapshot['price_dong'] ?? 0),
                    'options_summary' => $snapshot['options_summary'] ?? null,
                ],
                'received_quantity' => $item->received_quantity,
                'restock' => (bool) $item->restock,
                'restocked_quantity' => $item->restocked_quantity,
            ];
        })->all();

        $history = $request->events->map(fn (AfterSaleRequestEvent $event): array => [
            'id' => (int) $event->id,
            'event_type' => (string) $event->event_type,
            'actor_type' => (string) $event->actor_type,
            'actor_id' => $event->actor_id,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'note' => $event->note,
            'meta' => $event->meta,
            'created_at' => $event->created_at?->toIso8601String(),
        ])->all();

        $allowedActions = $this->allowedActions($request, $viewer);
        $conversionMaxRefund = null;

        if (in_array('propose_conversion', $allowedActions, true) && $request->order !== null) {
            $limits = $this->accounting->receivedRefundLimits($request->order, $request);
            $conversionMaxRefund = max(0, min($limits['max_received_dong'], $limits['available_dong']));
        }

        return [
            'id' => (int) $request->id,
            'request_number' => (string) $request->request_number,
            'order_id' => (int) $request->order_id,
            'order_number' => (string) ($request->order->order_number ?? ''),
            'customer_id' => $request->customer_id === null ? null : (int) $request->customer_id,
            'customer_name' => (string) ($request->order->customer_name ?? ''),
            'customer_email' => $request->order?->customer_email,
            'customer_phone' => $request->order?->customer_phone,
            'type' => (string) $request->type,
            'status' => (string) $request->status,
            'reason_code' => (string) $request->reason_code,
            'reason_note' => $request->reason_note,
            'amount_mode' => $request->amount_mode,
            'requested_amount_dong' => $request->requested_amount_dong === null ? null : (int) $request->requested_amount_dong,
            'approved_amount_dong' => $request->approved_amount_dong === null ? null : (int) $request->approved_amount_dong,
            'selected_paid_total_dong' => (int) collect($items)->sum('line_paid_dong'),
            'bank_account' => $bank,
            'items' => $items,
            'evidence' => $evidence,
            'shipping_address' => $request->shipping_address,
            'return_address' => $request->return_address,
            'return_carrier' => $request->return_carrier,
            'return_tracking_number' => $request->return_tracking_number,
            'replacement_carrier' => $request->replacement_carrier,
            'replacement_tracking_number' => $request->replacement_tracking_number,
            'inspection_note' => $request->inspection_note,
            'inspected_at' => $request->inspected_at?->toIso8601String(),
            'decision_note' => $request->decision_note,
            'decided_at' => $request->decided_at?->toIso8601String(),
            'rejection_reason' => $request->rejection_reason,
            'refund' => $refund,
            'exchange_order' => $exchangeOrder,
            'conversion' => $conversion,
            'conversion_max_refund_dong' => $conversionMaxRefund,
            'reconciliation_required' => (bool) $request->reconciliation_required,
            'reconciliation_note' => $request->reconciliation_note,
            'transfer_instructions' => $transferInstructions,
            'allowed_actions' => $allowedActions,
            'history' => $history,
            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
            'completed_at' => $request->completed_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bankAccount(AfterSaleRequest $request, bool $full): ?array
    {
        if ($request->bank_name === null
            && $request->bank_account_number === null
            && $request->bank_account_holder === null) {
            return null;
        }

        $number = (string) ($request->bank_account_number ?? '');
        $holder = (string) ($request->bank_account_holder ?? '');
        $masked = '****'.substr($number, -4);

        return [
            'bank_name' => (string) ($request->bank_name ?? ''),
            'account_number' => $full && $number !== '' ? $number : null,
            'account_holder' => $full && $holder !== '' ? $holder : null,
            'masked_account_number' => $masked,
        ];
    }

    /**
     * @param  array{type?:string, customer_id?:int|null, role?:string|null, user_id?:int|null, permissions?:array<int,string>}  $viewer
     * @return array<int, string>
     */
    private function allowedActions(AfterSaleRequest $request, array $viewer): array
    {
        $isCustomer = ($viewer['type'] ?? '') === 'customer';
        $role = (string) ($viewer['role'] ?? '');
        $permissions = (array) ($viewer['permissions'] ?? []);
        $has = fn (string $permission): bool => in_array('*', $permissions, true)
            || in_array($permission, $permissions, true);
        $isOwner = ! $isCustomer && $role === 'owner';
        $actions = [];

        if ($isCustomer) {
            if (in_array($request->status, AfterSaleRequest::CUSTOMER_CANCELLABLE_STATUSES, true)) {
                $actions[] = 'cancel';
            }

            if ($request->isRefundType() && in_array($request->status, AfterSaleRequest::BANK_EDITABLE_STATUSES, true)) {
                $actions[] = 'update_bank_account';
            }

            if (in_array($request->type, [AfterSaleRequest::TYPE_EXCHANGE, AfterSaleRequest::TYPE_RETURN_REFUND], true)
                && $request->status === AfterSaleRequest::STATUS_WAITING_CUSTOMER_SHIP) {
                $actions[] = 'update_return_shipment';
            }

            if ($request->type === AfterSaleRequest::TYPE_EXCHANGE
                && $request->status === AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP
                && $request->conversion_status === 'pending') {
                $actions[] = 'respond_conversion';
            }

            return $actions;
        }

        $exchangeFullyRefunded = $request->type === AfterSaleRequest::TYPE_EXCHANGE
            && in_array($request->status, [AfterSaleRequest::STATUS_PENDING, AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP], true)
            && $request->order !== null
            && $this->accounting->isFullyRefunded($request->order);

        if ($request->status === AfterSaleRequest::STATUS_PENDING) {
            $canDecide = $request->isRefundType() ? $isOwner : $has('returns.process');

            if ($canDecide) {
                if (! $exchangeFullyRefunded) {
                    $actions[] = 'accept';
                }
                $actions[] = 'reject';
            }
        }

        if (in_array($request->type, [AfterSaleRequest::TYPE_EXCHANGE, AfterSaleRequest::TYPE_RETURN_REFUND], true)
            && $has('returns.process')) {
            if ($request->status === AfterSaleRequest::STATUS_SHIPPING_BACK) {
                $actions[] = 'mark_received';
            }

            if (in_array($request->status, [AfterSaleRequest::STATUS_SHIPPING_BACK, AfterSaleRequest::STATUS_WAITING_INSPECTION], true)) {
                $actions[] = 'inspect';
            }
        }

        if ($request->type === AfterSaleRequest::TYPE_EXCHANGE) {
            if ($request->status === AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP
                && $request->conversion_status !== 'pending'
                && ! $exchangeFullyRefunded) {
                if ($isOwner) {
                    $actions[] = 'propose_conversion';
                }

                if ($has('returns.process')) {
                    $actions[] = 'ship_replacement';
                }
            }

            if ($request->status === AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING && $has('returns.process')) {
                $actions[] = 'confirm_replacement_delivered';
            }
        }

        if ($request->isRefundType() && $isOwner) {
            if ($request->status === AfterSaleRequest::STATUS_WAITING_REFUND) {
                if ($request->conversion_status !== 'accepted') {
                    $actions[] = 'adjust_refund_amount';
                }
                $actions[] = 'start_refund';
            }

            if ($request->status === AfterSaleRequest::STATUS_TRANSFERRING) {
                if ($request->reconciliation_required) {
                    $actions[] = 'reconcile_refund';
                } else {
                    $actions[] = 'confirm_refund';
                    $actions[] = 'report_refund_failure';
                }
            }
        }

        return $actions;
    }
}
