<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Order;
use App\Models\OrderReturn;
use Exception;
use Illuminate\Support\Facades\DB;

class ReturnService
{
    protected InventoryService $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    public function processReturn(int $orderId, string $reason, string $status = 'pending', array $imageMediaIds = [])
    {
        return DB::transaction(function () use ($orderId, $reason, $status, $imageMediaIds) {
            $order = Order::with('items')->findOrFail($orderId);

            // Create return record
            $orderReturn = OrderReturn::create([
                'order_id' => $orderId,
                'reason' => $reason,
                'status' => $status,
                'image_media_ids' => $imageMediaIds === [] ? null : array_values($imageMediaIds),
            ]);

            // Update order fulfillment status
            $order->update([
                'fulfillment_status' => 'returned',
                'status' => 'cancelled', // Assuming cancelled overall
            ]);

            // Restock items if return is restocked
            if ($status === 'restocked') {
                $this->restockOrderItems($order);
            }

            return $orderReturn;
        });
    }

    public function restockReturn(int $returnId)
    {
        return DB::transaction(function () use ($returnId) {
            $orderReturn = OrderReturn::findOrFail($returnId);

            if ($orderReturn->status === 'restocked') {
                throw new Exception('Return is already restocked.');
            }

            $order = Order::with('items')->findOrFail($orderReturn->order_id);

            // Restock items using InventoryService
            $this->restockOrderItems($order);

            $orderReturn->update(['status' => 'restocked']);

            return $orderReturn;
        });
    }

    protected function restockOrderItems(Order $order)
    {
        $defaultLocation = Location::query()->where('is_default', true)->first();

        if (! $defaultLocation) {
            throw new Exception('A default inventory location must be configured before restocking a return.');
        }

        foreach ($order->items as $item) {
            if (! $item->variant_id) {
                continue;
            }

            $this->inventoryService->adjustInventory(
                $defaultLocation->id,
                $item->variant_id,
                $item->quantity,
                'on_hand',
                "Order #{$order->order_number} returned"
            );
        }
    }
}
