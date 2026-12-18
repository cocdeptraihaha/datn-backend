<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\CodSettlement;
use App\Models\CodSettlementItem;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class CodSettlementService
{
    public function __construct(private readonly CodCollectionService $cod) {}

    /**
     * Reconcile a batch of COD remittances.
     *
     * Only an exact batch creates remittance evidence on the orders. Any
     * difference is stored as a discrepancy and never posted to an order.
     *
     * @param  array<int, int|string>  $orderIds
     */
    public function create(array $orderIds, int $receivedAmount, string $reference, ?string $note, int $actorId): CodSettlement
    {
        return DB::transaction(function () use ($orderIds, $receivedAmount, $reference, $note, $actorId) {
            $ids = array_values(array_unique(array_map('intval', $orderIds)));

            $orders = Order::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            if ($orders->count() !== count($ids)) {
                throw new CheckoutException('order_not_found', 'Một hoặc nhiều đơn không tồn tại.');
            }

            $expectedDong = 0;

            foreach ($orders as $order) {
                if ($order->payment_method !== 'cod') {
                    throw new CheckoutException('not_cod_order', 'Chỉ đơn COD mới được đối soát theo đợt.');
                }

                if ($order->cod_collected_at === null) {
                    throw new CheckoutException('not_collected_yet', 'Chưa ghi nhận khách đã trả tiền cho đơn này.');
                }

                if ($order->cod_remitted_at !== null) {
                    throw new CheckoutException('already_remitted', 'Đơn này đã được ghi nhận shop nhận tiền.');
                }

                $expectedDong += (int) $order->cod_collected_dong;
            }

            $differenceDong = $receivedAmount - $expectedDong;
            $matched = $differenceDong === 0;

            $settlement = CodSettlement::create([
                'reference' => $reference,
                'note' => $note,
                'expected_dong' => $expectedDong,
                'received_dong' => $receivedAmount,
                'difference_dong' => $differenceDong,
                'status' => $matched ? CodSettlement::MATCHED : CodSettlement::DISCREPANCY,
                'actor_id' => $actorId,
            ]);

            foreach ($orders as $order) {
                $orderExpected = (int) $order->cod_collected_dong;

                CodSettlementItem::create([
                    'cod_settlement_id' => $settlement->id,
                    'order_id' => $order->id,
                    'expected_dong' => $orderExpected,
                    'matched_dong' => $matched ? $orderExpected : 0,
                    'difference_dong' => $matched ? 0 : $orderExpected,
                    'status' => $matched ? 'settled' : 'discrepancy',
                ]);
            }

            if ($matched) {
                foreach ($orders as $order) {
                    $this->cod->recordMerchantRemitted(
                        $order,
                        $actorId,
                        (int) $order->cod_collected_dong,
                        $reference,
                        $note,
                    );
                }
            }

            return $settlement->fresh(['items.order:id,order_number']);
        });
    }
}
