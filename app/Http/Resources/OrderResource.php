<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\UserTenant;
use App\Services\Orders\OrderLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Merchant-admin detail (money evidence, allowed actions). Off by default so
     * the same resource can back the public checkout and order-lookup responses
     * without leaking courier/bank references or audit notes.
     */
    protected bool $adminDetail = false;

    public function withAdminDetail(bool $enabled = true): self
    {
        $this->adminDetail = $enabled;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'status' => $this->status,
            'financial_status' => $this->financial_status,
            'fulfillment_status' => $this->fulfillment_status,
            'payment_method' => $this->payment_method,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'shipping_total' => $this->shipping_total,
            'grand_total' => $this->grand_total,
            'shipping_address' => $this->shipping_address,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Chỉ có khi call site dùng withExists('bankHubPayment as uses_bank_hub').
            // Giữ nguyên kiểu boolean thật mà withExists sinh ra.
            'uses_bank_hub' => $this->when(
                array_key_exists('uses_bank_hub', $this->resource->getAttributes()),
                fn () => (bool) $this->uses_bank_hub,
            ),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'returns' => OrderReturnResource::collection($this->whenLoaded('returns')),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer
                ? CustomerSummaryResource::make($this->customer)
                : null),

            // Merchant-admin-only: money evidence and the actions the current
            // order state permits. Public storefront/customer responses never
            // include these keys.
            'cod' => $this->when($this->adminDetail, fn () => [
                'collected_at' => $this->cod_collected_at?->toIso8601String(),
                'collected_dong' => $this->cod_collected_dong,
                'collection_reference' => $this->cod_collection_reference,
                'remitted_at' => $this->cod_remitted_at?->toIso8601String(),
                'remitted_dong' => $this->cod_remitted_dong,
                'remittance_reference' => $this->cod_remittance_reference,
                'pending_remittance' => $this->cod_collected_at !== null && $this->cod_remitted_at === null,
            ]),
            'lifecycle' => $this->when($this->adminDetail, fn () => [
                'confirmed_at' => $this->confirmed_at?->toIso8601String(),
                'delivered_at' => $this->delivered_at?->toIso8601String(),
                'completed_at' => $this->completed_at?->toIso8601String(),
                'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            ]),
            'allowed_actions' => $this->when($this->adminDetail, fn () => $this->allowedActions()),
            'payment_events' => $this->when(
                $this->adminDetail && $this->relationLoaded('paymentEvents'),
                fn () => $this->paymentEvents->map(fn ($event): array => [
                    'event_type' => $event->event_type,
                    'amount_dong' => $event->amount_dong,
                    'is_sandbox' => $event->is_sandbox,
                    'evidence_type' => $event->evidence_type,
                    'evidence_reference' => $event->evidence_reference,
                    'note' => $event->note,
                    'occurred_at' => $event->occurred_at?->toIso8601String(),
                ])->all(),
            ),
        ];
    }

    /**
     * Actions the merchant UI may offer.
     *
     * Derived by asking the same `OrderLifecycleService` gates the controllers
     * use — so an advertised action is exactly one the API would accept — then
     * filtered by the observer's role/permissions so no action is advertised
     * that the caller could not actually perform.
     *
     * @return array<int, string>
     */
    private function allowedActions(): array
    {
        $membership = request()->attributes->get('tenant_membership');
        $granted = $membership instanceof UserTenant
            ? array_flip($membership->effectivePermissions())
            : [];
        $role = $membership instanceof UserTenant ? (string) $membership->role : '';
        $isOwnerOrAdmin = in_array($role, ['owner', 'admin'], true) || isset($granted['*']);
        $has = fn (string $permission): bool => isset($granted['*']) || isset($granted[$permission]);

        $legal = fn (string $axis, string $target): bool => $this->lifecycleAllows($axis, $target);

        // "complete" is only meaningful once delivered; the lifecycle gate already
        // enforces that, so deriving from it removes the earlier drift.
        $actions = [];

        if ($has('orders.update_status')) {
            if ($legal('status', 'confirmed')) {
                $actions[] = 'confirm';
            }

            if ($legal('status', 'completed')) {
                $actions[] = 'complete';
            }

            if ($legal('status', 'cancelled')) {
                $actions[] = 'cancel';
            }

            // COD collection is staff work gated by orders.update_status. An
            // order already paid (any method) or cancelled has nothing to collect.
            if ($this->payment_method === 'cod'
                && $this->cod_collected_at === null
                && $this->financial_status !== 'paid'
                && $this->status !== 'cancelled') {
                $actions[] = 'record_cod_collection';
            }
        }

        // Remittance marks the order paid and the endpoint is owner/admin-only.
        if ($isOwnerOrAdmin
            && $this->payment_method === 'cod'
            && $this->cod_collected_at !== null
            && $this->cod_remitted_at === null) {
            $actions[] = 'record_cod_remittance';
        }

        if ($has('fulfillments.update_status')) {
            if ($legal('fulfillment_status', 'fulfilled')) {
                $actions[] = 'dispatch';
            }

            if ($legal('fulfillment_status', 'delivered')) {
                $actions[] = 'mark_delivered';
            }
        }

        return $actions;
    }

    /**
     * Ask the authoritative lifecycle gate whether a transition is allowed,
     * without duplicating its rules here.
     */
    private function lifecycleAllows(string $axis, string $target): bool
    {
        $lifecycle = app(OrderLifecycleService::class);

        try {
            match ($axis) {
                'status' => $lifecycle->assertStatusTransition($this->resource, $target),
                'fulfillment_status' => $lifecycle->assertFulfillmentTransition($this->resource, $target),
                'financial_status' => $lifecycle->assertFinancialTransition($this->resource, $target),
            };

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
