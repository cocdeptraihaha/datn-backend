<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\UserTenant;
use App\Services\AfterSales\AfterSaleAccountingService;
use App\Services\Orders\MerchantOrderCancellationService;
use App\Services\Orders\OrderLifecycleService;
use App\Support\OrderRequestData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    protected bool $adminDetail = false;

    protected bool $includeAllowedActions = false;

    protected bool $includeRefundLinks = false;

    protected bool $includeItemPreview = false;

    protected bool $includeItemImages = false;

    /** @var array{allowed:bool,refund_dong:int,reason:?string,code:?string}|null */
    private ?array $cancellationPreview = null;

    public function withAdminDetail(bool $enabled = true): self
    {
        $this->adminDetail = $enabled;

        return $this;
    }

    public function withAllowedActions(bool $enabled = true): self
    {
        $this->includeAllowedActions = $enabled;

        return $this;
    }

    public function withRefundLinks(): self
    {
        $this->includeRefundLinks = true;

        return $this;
    }

    public function withItemPreview(): self
    {
        $this->includeItemPreview = true;

        return $this;
    }

    public function withItemImages(): self
    {
        $this->includeItemImages = true;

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
            'uses_bank_hub' => $this->when(
                array_key_exists('uses_bank_hub', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('uses_bank_hub'),
            ),
            'items' => $this->whenLoaded('items', function () {
                $returnable = $this->adminDetail ? $this->returnableQuantities() : [];

                return $this->items->map(function ($item) use ($returnable) {
                    $resource = OrderItemResource::make($item);

                    if ($this->adminDetail) {
                        $resource->withReturnableQuantity((int) ($returnable[$item->id] ?? 0));
                    }

                    if ($this->adminDetail || $this->includeItemImages) {
                        $resource->withImageUrl();
                    }

                    return $resource->resolve();
                })->all();
            }),
            'item_preview' => $this->when(
                $this->includeItemPreview && $this->relationLoaded('items'),
                function () {
                    $item = $this->items->first();

                    return $item ? Arr::only(OrderItemResource::make($item)->withImageUrl()->resolve(), [
                        'product_name', 'variant_title', 'options_snapshot', 'image_url',
                    ]) : null;
                },
            ),
            'other_items_count' => $this->when(
                $this->includeItemPreview && $this->relationLoaded('items'),
                fn () => max(0, $this->items->count() - 1),
            ),
            'refund_links' => $this->when(
                $this->includeRefundLinks && $this->relationLoaded('refunds'),
                fn () => $this->refunds->sortByDesc('id')->values()->map(fn (OrderRefund $refund): array => [
                    'id' => $refund->id,
                    'status' => $refund->status,
                ])->all(),
            ),
            'returns' => OrderReturnResource::collection($this->whenLoaded('returns')),
            'refunds' => $this->when($this->adminDetail, function () {
                $refunds = $this->relationLoaded('refunds')
                    ? $this->refunds
                    : OrderRefund::query()->where('order_id', $this->id)->with('order:id,order_number')->latest('id')->get();

                return $refunds->map(fn (OrderRefund $refund): array => $refund->toApiArray())->all();
            }),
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
            'merchant_cancellation' => $this->when(
                ($this->adminDetail || $this->includeAllowedActions) && $this->canManageOrders(),
                fn () => $this->merchantCancellationPreview(),
            ),
            'allowed_actions' => $this->when(
                $this->adminDetail || $this->includeAllowedActions,
                fn () => $this->allowedActions(),
            ),
            'payment_events' => $this->when(
                $this->adminDetail && $this->relationLoaded('paymentEvents'),
                fn () => $this->paymentEvents->map(fn ($event): array => [
                    'event_type' => $event->event_type,
                    'amount_dong' => $event->amount_dong,
                    'is_sandbox' => $event->is_sandbox,
                    'evidence_type' => $event->evidence_type,
                    'evidence_reference' => $event->evidence_reference,
                    'note' => $event->note,
                    'occurred_at' => $event->occurred_at->toIso8601String(),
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

        $actions = [];

        if ($has('orders.update_status')) {
            if ($legal('status', 'confirmed')) {
                $actions[] = 'confirm';
            }

            if ($legal('status', 'completed')) {
                $actions[] = 'complete';
            }

            if ($this->merchantCancellationPreview()['allowed']) {
                $actions[] = 'cancel';
            }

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

        if ($has('returns.process')
            && $has('returns.restock')
            && $this->fulfillment_status === 'delivered'
            && $this->status !== 'cancelled'
            && array_sum($this->returnableQuantities()) > 0) {
            $actions[] = 'return_to_inventory';
        }

        return $actions;
    }

    /**
     * @return array<int, int>
     */
    private function returnableQuantities(): array
    {
        $returns = $this->relationLoaded('returns') ? $this->returns : $this->returns()->get();
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        $returned = OrderRequestData::returnedQuantities($items, $returns);

        foreach (app(AfterSaleAccountingService::class)->afterSaleConsumedQuantities($this->resource) as $id => $quantity) {
            $returned[$id] = ($returned[$id] ?? 0) + (int) $quantity;
        }

        $result = [];

        foreach ($items as $item) {
            if (! $item->variant_id) {
                $result[(int) $item->id] = 0;

                continue;
            }

            $result[(int) $item->id] = max(0, (int) $item->quantity - ($returned[(int) $item->id] ?? 0));
        }

        return $result;
    }

    private function canManageOrders(): bool
    {
        $membership = request()->attributes->get('tenant_membership');
        if (! $membership instanceof UserTenant) {
            return false;
        }
        $permissions = $membership->effectivePermissions();

        return in_array('*', $permissions, true) || in_array('orders.update_status', $permissions, true);
    }

    /** @return array{allowed:bool,refund_dong:int,reason:?string,code:?string} */
    private function merchantCancellationPreview(): array
    {
        return $this->cancellationPreview ??= app(MerchantOrderCancellationService::class)->preview($this->resource);
    }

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
