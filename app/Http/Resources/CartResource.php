<?php

namespace App\Http\Resources;

use App\Models\Cart;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Cart
 */
class CartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'session_id' => $this->session_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // `items` luôn được load ở mọi endpoint giỏ hàng; nếu giỏ rỗng thì
            // phải là mảng rỗng, không phải null/không có key.
            'items' => CartItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
