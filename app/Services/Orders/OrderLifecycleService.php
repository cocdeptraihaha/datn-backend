<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\Order;

/**
 * The single allowed-transition gate for order status axes.
 *
 * Anything outside the matrix in the P0/P2 plan is rejected, so a stale tab or
 * a crafted request cannot move an order backwards or resurrect a canonically
 * closed one.
 */
class OrderLifecycleService
{
    /** @var array<string, array<int, string>> */
    public const STATUS_TRANSITIONS = [
        'open' => ['confirmed', 'cancelled'],
        'confirmed' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** @var array<string, array<int, string>> */
    public const FULFILLMENT_TRANSITIONS = [
        'unfulfilled' => ['fulfilled'],
        'fulfilled' => ['delivered'],
        'delivered' => [],
        'returned' => [],
    ];

    /** @var array<string, array<int, string>> */
    public const FINANCIAL_TRANSITIONS = [
        'pending' => ['paid'],
        'paid' => [],
        'refunded' => [],
    ];

    public function assertStatusTransition(Order $order, string $target): void
    {
        $allowed = self::STATUS_TRANSITIONS[$order->status] ?? [];

        if (! in_array($target, $allowed, true)) {
            throw new CheckoutException(
                'invalid_status_transition',
                "Không thể chuyển đơn từ \"{$order->status}\" sang \"{$target}\".",
                ['from' => $order->status, 'to' => $target],
            );
        }

        if ($target === 'completed' && $order->fulfillment_status !== 'delivered') {
            throw new CheckoutException(
                'completion_requires_delivery',
                'Chỉ hoàn thành đơn đã giao cho khách.',
                ['fulfillment_status' => $order->fulfillment_status],
            );
        }

        // Cancelling after dispatch would have to pull physical stock back from
        // a courier; `releaseForOrder` cannot undo a committed reservation, so
        // any dispatch state blocks cancellation here (P3 owns returns).
        if ($target === 'cancelled' && in_array($order->fulfillment_status, ['fulfilled', 'delivered'], true)) {
            throw new CheckoutException(
                'cancel_after_dispatch',
                'Không thể hủy đơn đã bắt đầu giao; trả hàng/hủy sau giao thuộc quy trình P3.',
                ['fulfillment_status' => $order->fulfillment_status],
            );
        }

        // Guarding irreversible money facts: once a customer has paid (COD
        // collected) or the QR/bank money arrived, cancelling would need a
        // refund/reversal flow that is out of scope (P3). Refuse instead of
        // silently losing the payment trail.
        if ($target === 'cancelled' && $order->cod_collected_at !== null) {
            throw new CheckoutException(
                'cancel_after_payment',
                'Đơn đã ghi nhận thu tiền. Hoàn tiền/hủy sau thanh toán thuộc quy trình P3.',
            );
        }

        if ($target === 'cancelled' && $order->financial_status === 'paid') {
            throw new CheckoutException(
                'cancel_after_payment',
                'Đơn đã thanh toán. Hoàn tiền/hủy sau thanh toán thuộc quy trình P3.',
            );
        }
    }

    public function assertFulfillmentTransition(Order $order, string $target): void
    {
        $allowed = self::FULFILLMENT_TRANSITIONS[$order->fulfillment_status] ?? [];

        if (! in_array($target, $allowed, true)) {
            throw new CheckoutException(
                'invalid_fulfillment_transition',
                "Không thể chuyển giao hàng từ \"{$order->fulfillment_status}\" sang \"{$target}\".",
            );
        }

        if ($order->status === 'cancelled') {
            throw new CheckoutException('fulfillment_on_cancelled', 'Đơn đã hủy không thể giao.');
        }

        if ($target === 'fulfilled' && $order->status !== 'confirmed') {
            throw new CheckoutException('fulfillment_requires_confirmation', 'Chỉ giao đơn đã xác nhận.');
        }

        // A pending QR transfer must not be shipped: the money has not arrived,
        // and cancelling after dispatch would be impossible (see above).
        if ($target === 'fulfilled' && $order->payment_method === 'banking' && $order->financial_status !== 'paid') {
            throw new CheckoutException(
                'dispatch_before_payment',
                'Đơn chuyển khoản chưa thanh toán không thể bắt đầu giao.',
            );
        }
    }

    public function assertFinancialTransition(Order $order, string $target): void
    {
        $allowed = self::FINANCIAL_TRANSITIONS[$order->financial_status] ?? [];

        if (! in_array($target, $allowed, true)) {
            throw new CheckoutException(
                'invalid_financial_transition',
                "Không thể chuyển thanh toán từ \"{$order->financial_status}\" sang \"{$target}\".",
            );
        }
    }

    /**
     * Validate a full request against the PRE-STATE, then let the caller mutate.
     *
     * This is what stops a single PUT from combining `cancelled` + `fulfilled`
     * (or `completed` + `unfulfilled`): every axis is checked against the same
     * starting order, and the effective post-state must itself be legal.
     */
    public function assertTransitionSet(Order $order, array $changes): void
    {
        if (isset($changes['status']) && $changes['status'] !== $order->status) {
            $this->assertStatusTransition($order, (string) $changes['status']);
        }

        if (isset($changes['fulfillment_status']) && $changes['fulfillment_status'] !== $order->fulfillment_status) {
            $this->assertFulfillmentTransition($order, (string) $changes['fulfillment_status']);
        }

        if (isset($changes['financial_status']) && $changes['financial_status'] !== $order->financial_status) {
            $this->assertFinancialTransition($order, (string) $changes['financial_status']);
        }

        $status = $changes['status'] ?? $order->status;
        $fulfillment = $changes['fulfillment_status'] ?? $order->fulfillment_status;

        if ($status === 'cancelled' && $fulfillment !== 'unfulfilled') {
            throw new CheckoutException(
                'invalid_combined_transition',
                'Không thể vừa hủy đơn vừa thay đổi trạng thái giao hàng.',
            );
        }

        if ($status === 'completed' && $fulfillment !== 'delivered') {
            throw new CheckoutException(
                'completion_requires_delivery',
                'Chỉ hoàn thành đơn đã giao cho khách.',
            );
        }

        if ($fulfillment === 'fulfilled' && $status === 'open') {
            throw new CheckoutException(
                'fulfillment_requires_confirmation',
                'Chỉ giao đơn đã xác nhận.',
            );
        }
    }

    /**
     * Persist the transition plus its one-time timestamps. Each milestone is
     * stamped only once, on the request that actually enters that state.
     */
    public function apply(Order $order, array $changes): Order
    {
        $now = now();

        if (isset($changes['status']) && $changes['status'] !== $order->status) {
            if ($changes['status'] === 'confirmed' && $order->confirmed_at === null) {
                $changes['confirmed_at'] = $now;
            }

            if ($changes['status'] === 'completed' && $order->completed_at === null) {
                $changes['completed_at'] = $now;
            }

            if ($changes['status'] === 'cancelled' && $order->cancelled_at === null) {
                $changes['cancelled_at'] = $now;
            }
        }

        // `delivered_at` marks the hand-over moment for revenue reporting. It is
        // set only on the transition into `delivered`, so a later COD remittance
        // cannot shift the revenue to a different reporting period.
        if (isset($changes['fulfillment_status'])
            && $changes['fulfillment_status'] === 'delivered'
            && $order->fulfillment_status !== 'delivered'
            && $order->delivered_at === null) {
            $changes['delivered_at'] = $now;
        }

        $order->fill($changes);
        $order->save();

        return $order;
    }
}
