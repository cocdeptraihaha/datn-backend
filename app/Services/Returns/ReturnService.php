<?php

namespace App\Services\Returns;

use App\Exceptions\CheckoutException;
use App\Models\AfterSaleRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\ProductVariant;
use App\Services\Inventory\InventoryService;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReturnService
{
    protected InventoryService $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    public function processReturn(
        int $orderId,
        string $reason,
        string $status = 'pending',
        array $imageMediaIds = [],
        ?array $items = null,
        ?string $idempotencyKey = null,
    ) {
        return DB::transaction(function () use ($orderId, $reason, $status, $imageMediaIds, $items, $idempotencyKey) {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $order->load('items');

            $existingReturns = OrderReturn::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($items === null && $idempotencyKey !== null) {
                throw new CheckoutException('items_required', 'Cần gửi items khi dùng idempotency_key.', [], 422);
            }

            if ($idempotencyKey !== null) {
                $existing = $existingReturns->firstWhere('idempotency_key', $idempotencyKey);

                if ($existing !== null) {
                    if (! $this->payloadMatches($existing, $reason, $status, $imageMediaIds, $items)) {
                        throw new CheckoutException('idempotency_key_conflict', 'Idempotency key đã được dùng cho yêu cầu trả hàng khác.', [], 409);
                    }

                    return $existing;
                }
            }

            if (AfterSaleRequest::query()
                ->where('order_id', $order->id)
                ->whereIn('status', AfterSaleRequest::CONSUMING_STATUSES)
                ->exists()) {
                throw new CheckoutException(
                    'return_conflicts_with_after_sale',
                    'Đơn hàng đang có yêu cầu đổi trả/hoàn tiền theo quy trình mới; hãy xử lý tại mục Đổi trả / Hoàn tiền.',
                    [],
                    422,
                );
            }

            if ($items !== null) {
                if ($idempotencyKey === null || trim($idempotencyKey) === '') {
                    throw new CheckoutException('idempotency_key_required', 'Trả hàng từng dòng cần idempotency_key.', [], 422);
                }

                return $this->processPartialReturn($order, $existingReturns, $reason, $status, $imageMediaIds, $items, $idempotencyKey);
            }

            return $this->processLegacyReturn($order, $existingReturns, $reason, $status, $imageMediaIds, $idempotencyKey);
        }, 5);
    }

    private function processPartialReturn(
        Order $order,
        Collection $existingReturns,
        string $reason,
        string $status,
        array $imageMediaIds,
        array $items,
        string $idempotencyKey,
    ): OrderReturn {
        if ($order->fulfillment_status !== 'delivered' || $order->status === 'cancelled') {
            throw new CheckoutException('return_requires_delivery', 'Chỉ đơn đã giao mới có thể trả hàng theo từng dòng.', [], 422);
        }

        if ($items === []) {
            throw new CheckoutException('invalid_return_item', 'Yêu cầu trả hàng cần ít nhất một dòng.', [], 422);
        }

        $orderItems = $order->items->keyBy('id');
        $normalizedItems = [];
        $seen = [];

        foreach ($items as $line) {
            $lineId = isset($line['order_item_id']) ? (int) $line['order_item_id'] : 0;
            $quantity = isset($line['quantity']) ? (int) $line['quantity'] : 0;

            if ($lineId <= 0 || $quantity <= 0) {
                throw new CheckoutException('invalid_return_item', 'Dòng trả hàng phải có order_item_id và quantity là số nguyên dương.', [], 422);
            }

            if (isset($seen[$lineId])) {
                throw new CheckoutException('invalid_return_item', 'Mỗi dòng đơn hàng chỉ được trả một lần trong một yêu cầu.', [], 422);
            }
            $seen[$lineId] = true;

            /** @var OrderItem|null $orderItem */
            $orderItem = $orderItems->get($lineId);

            if ($orderItem === null) {
                throw new CheckoutException('invalid_return_item', 'Dòng đơn hàng không thuộc đơn này.', [], 422);
            }

            if (! $orderItem->variant_id || ! ProductVariant::query()->whereKey($orderItem->variant_id)->exists()) {
                throw new CheckoutException('invalid_return_variant', 'Dòng đơn hàng không có biến thể hợp lệ để trả kho.', [], 422);
            }

            $normalizedItems[] = ['order_item_id' => $lineId, 'quantity' => $quantity];
        }

        usort($normalizedItems, fn ($a, $b) => $a['order_item_id'] <=> $b['order_item_id']);
        $legacyFull = $existingReturns->contains(fn (OrderReturn $return) => $return->items === null);
        $returned = $this->returnedQuantities($order, $existingReturns, $legacyFull);

        foreach ($normalizedItems as $line) {
            $orderItem = $orderItems->get($line['order_item_id']);
            $remaining = max(0, (int) $orderItem->quantity - ($returned[$line['order_item_id']] ?? 0));

            if ($line['quantity'] > $remaining) {
                throw new CheckoutException(
                    'return_exceeds_quantity',
                    'Số lượng trả vượt quá số lượng còn có thể trả.',
                    ['order_item_id' => $line['order_item_id'], 'remaining' => $remaining],
                    422,
                );
            }

            $returned[$line['order_item_id']] = ($returned[$line['order_item_id']] ?? 0) + $line['quantity'];
        }

        $orderReturn = OrderReturn::create([
            'order_id' => $order->id,
            'reason' => $reason,
            'status' => $status,
            'image_media_ids' => $imageMediaIds === [] ? null : array_values($imageMediaIds),
            'items' => $normalizedItems,
            'idempotency_key' => $idempotencyKey,
        ]);

        $totalOrdered = (int) $order->items->sum('quantity');

        if ($totalOrdered > 0 && (int) array_sum($returned) >= $totalOrdered) {
            $order->update([
                'fulfillment_status' => 'returned',
                'status' => 'cancelled',
            ]);
        }

        if ($status === 'restocked') {
            $this->restockItems($order, $normalizedItems);
        }

        return $orderReturn;
    }

    private function processLegacyReturn(
        Order $order,
        Collection $existingReturns,
        string $reason,
        string $status,
        array $imageMediaIds,
        ?string $idempotencyKey,
    ): OrderReturn {
        if ($existingReturns->isNotEmpty()) {
            throw new CheckoutException('return_exceeds_quantity', 'Đơn hàng đã có yêu cầu trả hàng trước đó.', [], 422);
        }

        $orderReturn = OrderReturn::create([
            'order_id' => $order->id,
            'reason' => $reason,
            'status' => $status,
            'image_media_ids' => $imageMediaIds === [] ? null : array_values($imageMediaIds),
            'items' => null,
            'idempotency_key' => $idempotencyKey,
        ]);

        $order->update([
            'fulfillment_status' => 'returned',
            'status' => 'cancelled',
        ]);

        if ($status === 'restocked') {
            $this->restockItems($order, null);
        }

        return $orderReturn;
    }

    public function restockReturn(int $returnId)
    {
        return DB::transaction(function () use ($returnId) {
            $orderReturn = OrderReturn::query()->findOrFail($returnId);
            $order = Order::query()->lockForUpdate()->findOrFail($orderReturn->order_id);
            $order->load('items');
            $orderReturn = OrderReturn::query()->lockForUpdate()->findOrFail($returnId);

            if ($orderReturn->status === 'restocked') {
                throw new Exception('Return is already restocked.');
            }

            $this->restockItems($order, $orderReturn->items);
            $orderReturn->update(['status' => 'restocked']);

            return $orderReturn;
        }, 5);
    }

    private function restockItems(Order $order, ?array $items): void
    {
        if ($items === null) {
            $items = $order->items
                ->map(fn (OrderItem $item) => [
                    'order_item_id' => (int) $item->id,
                    'quantity' => (int) $item->quantity,
                ])
                ->all();
        }

        foreach ($items as $line) {
            $item = $order->items->firstWhere('id', (int) $line['order_item_id']);

            if ($item === null || ! $item->variant_id) {
                continue;
            }

            $quantity = (int) $line['quantity'];

            if ($quantity < 1) {
                continue;
            }

            $this->inventoryService->restock((int) $item->variant_id, $quantity);
        }
    }

    private function returnedQuantities(Order $order, Collection $existingReturns, bool $legacyFull): array
    {
        $returned = [];

        if ($legacyFull) {
            foreach ($order->items as $item) {
                $returned[(int) $item->id] = (int) $item->quantity;
            }

            return $returned;
        }

        foreach ($existingReturns as $return) {
            foreach (($return->items ?? []) as $line) {
                $id = (int) ($line['order_item_id'] ?? 0);
                $returned[$id] = ($returned[$id] ?? 0) + (int) ($line['quantity'] ?? 0);
            }
        }

        return $returned;
    }

    private function payloadMatches(
        OrderReturn $existing,
        string $reason,
        string $status,
        array $imageMediaIds,
        ?array $items,
    ): bool {
        $existingImages = array_map('intval', $existing->image_media_ids ?? []);
        $incomingImages = array_map('intval', array_values($imageMediaIds));
        sort($existingImages);
        sort($incomingImages);

        if ($existing->reason !== $reason
            || (string) $existing->status !== $status
            || $existingImages !== $incomingImages) {
            return false;
        }

        return $this->normalizeItems($existing->items) === $this->normalizeItems($items);
    }

    private function normalizeItems(?array $items): ?array
    {
        if ($items === null) {
            return null;
        }

        $normalized = [];

        foreach ($items as $line) {
            $normalized[] = [
                'order_item_id' => (int) ($line['order_item_id'] ?? 0),
                'quantity' => (int) ($line['quantity'] ?? 0),
            ];
        }

        usort($normalized, fn ($a, $b) => $a['order_item_id'] <=> $b['order_item_id']);

        return $normalized;
    }
}
