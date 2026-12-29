<?php

namespace App\Services\AfterSales;

use App\Models\AfterSaleRequest;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Inventory\InventoryService;
use App\Support\Money;
use Illuminate\Support\Carbon;

class AfterSaleEligibilityService
{
    public function __construct(
        private readonly AfterSaleAccountingService $accounting,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forOrder(Order $order): array
    {
        $order->loadMissing('items.variant');

        $totals = $this->accounting->refundTotals($order);
        $paid = $this->accounting->isPaid($order);
        $blockers = [];
        $mode = 'none';
        $eligibleUntil = null;

        if (! $paid) {
            $blockers[] = 'order_not_paid';
        }

        if ($paid && $order->status === 'cancelled') {
            if ($order->delivered_at === null && (string) $order->fulfillment_status === 'unfulfilled') {
                $mode = 'cancelled_refund';
            } else {
                $blockers[] = 'cancelled_after_delivery';
            }
        } elseif ($paid && $order->status !== 'cancelled' && $order->fulfillment_status === 'delivered') {
            $mode = 'delivered';

            if ($order->delivered_at === null) {
                $blockers[] = 'delivery_time_missing';
            } else {
                $eligibleUntil = $order->delivered_at->copy()->addDays(7)->toIso8601String();

                if (Carbon::now()->greaterThan($order->delivered_at->copy()->addDays(7))) {
                    $blockers[] = 'return_window_expired';
                }
            }
        } elseif ($paid) {
            $blockers[] = $order->status === 'cancelled'
                ? 'order_cancelled'
                : 'order_not_delivered';
        }

        $quantities = $this->accounting->eligibleQuantities($order);
        $replacementCache = [];
        $items = [];
        $hasEligible = false;

        foreach ($order->items as $item) {
            $counts = $quantities[(int) $item->id] ?? [
                'purchased' => (int) $item->quantity,
                'in_progress' => 0,
                'processed' => 0,
                'eligible' => 0,
            ];

            if ($counts['eligible'] > 0) {
                $hasEligible = true;
            }

            $variant = $item->variant;
            $productId = $variant?->product_id;
            $linePaid = $this->accounting->lineNetDong($item);
            $replacementVariants = [];

            if ($mode === 'delivered' && $productId !== null) {
                $cacheKey = $productId.'|'.$this->normalizePrice($item->price);
                $replacementCache[$cacheKey] ??= $this->replacementCandidates($productId, (string) $item->price);
                $replacementVariants = $replacementCache[$cacheKey];
            }

            $items[] = [
                'order_item_id' => (int) $item->id,
                'variant_id' => $item->variant_id ? (int) $item->variant_id : null,
                'product_id' => $productId ? (int) $productId : null,
                'product_name' => (string) $item->product_name,
                'variant_title' => $item->variant_title,
                'sku' => (string) $item->sku,
                'purchased_quantity' => $counts['purchased'],
                'in_progress_quantity' => $counts['in_progress'],
                'processed_quantity' => $counts['processed'],
                'eligible_quantity' => $counts['eligible'],
                'line_paid_dong' => $linePaid,
                'line_refund_cap_dong' => $this->accounting->linePaidForQuantity($item, $counts['eligible']),
                'replacement_variants' => $replacementVariants,
            ];
        }

        if ($mode !== 'none' && ! $hasEligible) {
            $blockers[] = 'no_eligible_items';
        }

        if ($this->accounting->isFullyRefunded($order, $totals)
            || ($mode === 'cancelled_refund' && $totals['refundable_dong'] <= 0)) {
            $blockers[] = 'no_refundable_amount';
        }

        $blockers = array_values(array_unique($blockers));
        $eligible = $mode !== 'none' && $blockers === [] && $hasEligible;
        $eligibleTypes = match ($mode) {
            'delivered' => AfterSaleRequest::TYPES,
            'cancelled_refund' => [AfterSaleRequest::TYPE_REFUND_ONLY],
            default => [],
        };

        return [
            'order' => [
                'id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
                'status' => (string) $order->status,
                'financial_status' => (string) $order->financial_status,
                'fulfillment_status' => (string) $order->fulfillment_status,
                'delivered_at' => $order->delivered_at?->toIso8601String(),
                'paid_dong' => $totals['paid_dong'],
                'refunded_dong' => $totals['confirmed_dong'],
                'held_refund_dong' => $totals['held_dong'],
                'refundable_dong' => $totals['refundable_dong'],
            ],
            'eligible' => $eligible,
            'mode' => $mode,
            'eligible_types' => $eligibleTypes,
            'eligible_until' => $eligibleUntil,
            'blockers' => $blockers,
            'items' => $items,
            'reason_codes' => AfterSaleRequest::REASON_CODES,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function replacementCandidates(int $productId, string $price): array
    {
        $targetCents = Money::toCents($price);
        $variants = ProductVariant::query()
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'product_id', 'sku', 'price', 'options_summary', 'is_active']);

        $matching = $variants->filter(
            fn (ProductVariant $variant): bool => Money::toCents((string) $variant->price) === $targetCents,
        );

        if ($matching->isEmpty()) {
            return [];
        }

        $availability = $this->inventory->availableForMany($matching->pluck('id')->map(fn ($id) => (int) $id)->all());
        $result = [];

        foreach ($matching as $variant) {
            $available = (int) ($availability[(int) $variant->id] ?? 0);

            if ($available <= 0) {
                continue;
            }

            $options = is_array($variant->options_summary) ? $variant->options_summary : [];
            $titleParts = array_values(array_filter(array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $options), fn ($value) => $value !== ''));

            $result[] = [
                'id' => (int) $variant->id,
                'sku' => (string) $variant->sku,
                'title' => $titleParts === [] ? (string) $variant->sku : implode(' / ', $titleParts),
                'price_dong' => Money::centsToDong(Money::toCents((string) $variant->price)),
                'available_quantity' => $available,
                'options_summary' => $options === [] ? null : $options,
            ];
        }

        return $result;
    }

    private function normalizePrice(string|int|float|null $price): string
    {
        return (string) Money::toCents($price);
    }
}
