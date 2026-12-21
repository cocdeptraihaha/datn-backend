<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    protected ?int $returnableQuantity = null;

    public function withReturnableQuantity(int $quantity): self
    {
        $this->returnableQuantity = $quantity;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'variant_id' => $this->variant_id,
            'product_name' => $this->product_name,
            'variant_title' => $this->variant_title,
            'sku' => $this->sku,
            'price' => $this->price,
            'quantity' => $this->quantity,
            'total' => $this->total,
            'options_snapshot' => $this->options_snapshot,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'returnable_quantity' => $this->when(
                $this->returnableQuantity !== null,
                fn () => (int) $this->returnableQuantity,
            ),
        ];
    }
}
