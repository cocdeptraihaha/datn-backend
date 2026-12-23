<?php

namespace App\Support;

use App\Models\OrderReturn;
use Illuminate\Support\Collection;

final class OrderRequestData
{
    public static function returnedQuantities(Collection $items, Collection $returns, ?bool $legacyFull = null): array
    {
        $legacyFull ??= $returns->contains(fn (OrderReturn $return) => $return->items === null);
        $returned = [];

        if ($legacyFull) {
            foreach ($items as $item) {
                $returned[(int) $item->id] = (int) $item->quantity;
            }

            return $returned;
        }

        foreach ($returns as $return) {
            foreach (($return->items ?? []) as $line) {
                $id = (int) ($line['order_item_id'] ?? 0);
                $returned[$id] = ($returned[$id] ?? 0) + (int) ($line['quantity'] ?? 0);
            }
        }

        return $returned;
    }

    public static function normalizeItems(array $items): array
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
}
