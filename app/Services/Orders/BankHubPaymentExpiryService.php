<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\BankHubPayment;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Services\InventoryService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Support\Facades\DB;

/**
 * Cancels unpaid Bank Hub payments whose deadline has passed.
 *
 * The payment row is always locked before the order, matching the IPN, simulate
 * and resume controllers, so every concurrent path serializes on the same order.
 * Old payment rows without a deadline are never selected.
 */
class BankHubPaymentExpiryService
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
        private readonly InventoryService $inventory,
    ) {}

    public function expireDue(): int
    {
        $expired = 0;

        BankHubPayment::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->whereNull('transaction_id')
            ->whereNull('paid_at')
            ->whereExists(function ($query): void {
                $query->select('orders.id')
                    ->from('orders')
                    ->whereColumn('orders.id', 'bank_hub_payments.order_id')
                    ->where('orders.payment_method', 'banking')
                    ->whereIn('orders.status', ['open', 'confirmed'])
                    ->where('orders.financial_status', 'pending')
                    ->where('orders.fulfillment_status', 'unfulfilled')
                    ->whereNull('orders.cod_collected_at');
            })
            ->chunkById(500, function ($payments) use (&$expired): void {
                foreach ($payments as $payment) {
                    if ($this->expireOne((int) $payment->order_id)) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    private function expireOne(int $orderId): bool
    {
        $changed = DB::transaction(function () use ($orderId): bool {
            $payment = BankHubPayment::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($payment === null
                || $payment->expires_at === null
                || $payment->expires_at->gt(now())
                || $payment->transaction_id !== null
                || $payment->paid_at !== null) {
                return false;
            }

            $order = Order::query()->lockForUpdate()->with('items')->find($orderId);

            if ($order === null
                || $order->payment_method !== 'banking'
                || $order->status === 'cancelled'
                || $order->financial_status !== 'pending') {
                return false;
            }

            try {
                $this->lifecycle->assertStatusTransition($order, 'cancelled');
            } catch (CheckoutException) {
                return false;
            }

            $this->lifecycle->apply($order, ['status' => 'cancelled']);

            if ($this->inventory->hasReservationHistory($order)) {
                $this->inventory->releaseForOrder($order);
            } else {
                $this->inventory->restoreLegacyStock($order);
            }

            DiscountRedemption::query()->where('order_id', $order->id)->delete();

            return true;
        });

        if ($changed) {
            DashboardCache::forgetAfterCommit();
        }

        return $changed;
    }
}
