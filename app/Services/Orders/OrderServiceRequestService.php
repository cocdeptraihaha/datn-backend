<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\OrderServiceRequest;
use App\Models\ProductVariant;
use App\Services\AfterSales\AfterSaleAccountingService;
use Illuminate\Support\Facades\DB;

class OrderServiceRequestService
{
    public function __construct(private readonly OrderRefundService $refunds) {}

    public function create(Order $order, array $data): OrderServiceRequest
    {
        return DB::transaction(function () use ($order, $data) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->load('items');

            $type = (string) $data['type'];
            $reason = trim((string) $data['reason']);
            $key = (string) $data['idempotency_key'];
            $items = $type === OrderServiceRequest::TYPE_RETURN
                ? $this->normalizeItems($data['items'] ?? [])
                : null;
            $amount = $type === OrderServiceRequest::TYPE_REFUND
                ? (int) $data['amount_dong']
                : null;

            $existing = OrderServiceRequest::query()
                ->where('order_id', $locked->id)
                ->where('idempotency_key', $key)
                ->first();
            if ($existing !== null) {
                if (! $this->payloadMatches($existing, $type, $reason, $items, $amount)) {
                    throw new CheckoutException(
                        'idempotency_key_conflict',
                        'Idempotency key đã được dùng cho yêu cầu khác.',
                        [],
                        409,
                    );
                }

                return $existing;
            }

            if ($type === OrderServiceRequest::TYPE_RETURN) {
                $this->assertReturnRequest($locked, $items);
            } else {
                $this->assertRefundRequest($locked, $amount, $reason);
            }

            return OrderServiceRequest::create([
                'order_id' => $locked->id,
                'type' => $type,
                'status' => OrderServiceRequest::STATUS_PENDING,
                'reason' => $reason,
                'items' => $items,
                'amount_dong' => $amount,
                'idempotency_key' => $key,
            ])->fresh();
        }, 5);
    }

    public function decide(Order $order, int $requestId, string $status, ?string $note): OrderServiceRequest
    {
        return DB::transaction(function () use ($order, $requestId, $status, $note) {
            $serviceRequest = OrderServiceRequest::query()
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->findOrFail($requestId);

            if ($serviceRequest->status !== OrderServiceRequest::STATUS_PENDING) {
                throw new CheckoutException(
                    'invalid_request_state',
                    'Chỉ yêu cầu đang chờ mới có thể xử lý.',
                    [],
                    422,
                );
            }

            $serviceRequest->update([
                'status' => $status,
                'decision_note' => $note === null ? null : trim($note),
            ]);

            return $serviceRequest->fresh();
        }, 5);
    }

    public function returnableQuantities(Order $order): array
    {
        $returns = OrderReturn::query()->where('order_id', $order->id)->get();
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $legacyFull = $returns->contains(fn (OrderReturn $return) => $return->items === null);
        $returned = [];

        if ($legacyFull) {
            foreach ($items as $item) {
                $returned[(int) $item->id] = (int) $item->quantity;
            }
        } else {
            foreach ($returns as $return) {
                foreach (($return->items ?? []) as $line) {
                    $id = (int) ($line['order_item_id'] ?? 0);
                    $returned[$id] = ($returned[$id] ?? 0) + (int) ($line['quantity'] ?? 0);
                }
            }
        }

        $afterSaleConsumed = app(AfterSaleAccountingService::class)->afterSaleConsumedQuantities($order);

        foreach ($afterSaleConsumed as $id => $quantity) {
            $returned[$id] = ($returned[$id] ?? 0) + (int) $quantity;
        }

        $result = [];

        foreach ($items as $item) {
            $result[(int) $item->id] = $item->variant_id
                ? max(0, (int) $item->quantity - ($returned[(int) $item->id] ?? 0))
                : 0;
        }

        return $result;
    }

    public function returnableItems(Order $order): array
    {
        if ($order->fulfillment_status !== 'delivered' || $order->status === 'cancelled') {
            return [];
        }

        $quantities = $this->returnableQuantities($order);
        $result = [];

        foreach ($quantities as $itemId => $quantity) {
            if ($quantity > 0) {
                $result[] = ['order_item_id' => $itemId, 'quantity' => $quantity];
            }
        }

        return $result;
    }

    public function refundableDong(Order $order): int
    {
        $paid = $this->refunds->paidDong($order);

        if ($order->financial_status !== 'paid' || $paid <= 0) {
            return 0;
        }

        $reserved = (int) OrderRefund::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                OrderRefund::PENDING,
                OrderRefund::APPROVED,
                OrderRefund::CONFIRMED,
            ])
            ->sum('amount_dong');

        $afterSaleHolds = app(AfterSaleAccountingService::class)->requestLevelHeldDong($order);

        return max(0, $paid - $reserved - $afterSaleHolds);
    }

    public function pendingReturnItemIds(Order $order): array
    {
        $ids = [];

        $pending = OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->where('type', OrderServiceRequest::TYPE_RETURN)
            ->where('status', OrderServiceRequest::STATUS_PENDING)
            ->get();

        foreach ($pending as $serviceRequest) {
            foreach (($serviceRequest->items ?? []) as $line) {
                $ids[(int) ($line['order_item_id'] ?? 0)] = true;
            }
        }

        return $ids;
    }

    public function hasPending(Order $order, string $type): bool
    {
        return OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->where('type', $type)
            ->where('status', OrderServiceRequest::STATUS_PENDING)
            ->exists();
    }

    private function assertReturnRequest(Order $order, array $items): void
    {
        if ($order->fulfillment_status !== 'delivered' || $order->status === 'cancelled') {
            throw new CheckoutException(
                'return_requires_delivery',
                'Chỉ đơn đã giao mới có thể gửi yêu cầu trả hàng.',
                [],
                422,
            );
        }

        if ($items === []) {
            throw new CheckoutException('invalid_return_item', 'Yêu cầu trả hàng cần ít nhất một dòng.', [], 422);
        }

        $orderItems = $order->items->keyBy('id');
        $returnable = $this->returnableQuantities($order);
        $seen = [];

        foreach ($items as $line) {
            $lineId = $line['order_item_id'];
            $quantity = $line['quantity'];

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
                throw new CheckoutException('invalid_return_variant', 'Dòng đơn hàng không có biến thể hợp lệ để trả.', [], 422);
            }

            $remaining = $returnable[$lineId] ?? 0;

            if ($quantity > $remaining) {
                throw new CheckoutException(
                    'return_exceeds_quantity',
                    'Số lượng trả vượt quá số lượng còn có thể trả.',
                    ['order_item_id' => $lineId, 'remaining' => $remaining],
                    422,
                );
            }
        }

        $pendingItemIds = $this->pendingReturnItemIds($order);

        foreach ($items as $line) {
            if (isset($pendingItemIds[$line['order_item_id']])) {
                throw new CheckoutException(
                    'pending_request_exists',
                    'Đã có yêu cầu trả hàng đang chờ xử lý cho các sản phẩm này.',
                    [],
                    422,
                );
            }
        }
    }

    private function assertRefundRequest(Order $order, int $amount, string $reason): void
    {
        if ($reason === '') {
            throw new CheckoutException('invalid_reason', 'Lý do không được để trống.', [], 422);
        }

        if ($order->financial_status !== 'paid') {
            throw new CheckoutException('order_not_paid', 'Chỉ đơn đã thanh toán mới có thể gửi yêu cầu hoàn tiền.', [], 422);
        }

        $paid = $this->refunds->paidDong($order);

        if ($paid <= 0) {
            throw new CheckoutException('no_paid_amount', 'Đơn chưa có số tiền thực thu để hoàn.', [], 422);
        }

        if ($this->hasPending($order, OrderServiceRequest::TYPE_REFUND)) {
            throw new CheckoutException(
                'pending_request_exists',
                'Đã có yêu cầu hoàn tiền đang chờ xử lý.',
                [],
                422,
            );
        }

        if ($amount > $this->refundableDong($order)) {
            throw new CheckoutException(
                'refund_exceeds_paid',
                'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.',
                ['paid_dong' => $paid, 'available_dong' => $this->refundableDong($order)],
                422,
            );
        }
    }

    private function normalizeItems(array $items): array
    {
        $normalized = [];

        foreach ($items as $line) {
            $normalized[] = [
                'order_item_id' => (int) ($line['order_item_id'] ?? 0),
                'quantity' => (int) ($line['quantity'] ?? 0),
            ];
        }

        usort($normalized, fn (array $a, array $b) => $a['order_item_id'] <=> $b['order_item_id']);

        return $normalized;
    }

    private function payloadMatches(
        OrderServiceRequest $existing,
        string $type,
        string $reason,
        ?array $items,
        ?int $amount,
    ): bool {
        if ($existing->type !== $type
            || (string) $existing->reason !== $reason
            || $existing->amount_dong !== $amount) {
            return false;
        }

        return $this->normalizeItems($existing->items ?? []) === ($items ?? []);
    }
}
