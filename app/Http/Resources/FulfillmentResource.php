<?php

namespace App\Http\Resources;

use App\Models\Fulfillment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Fulfillment
 */
class FulfillmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'status' => $this->status,
            'tracking_number' => $this->tracking_number,
            'shipping_provider' => $this->shipping_provider,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // index/show load `order`; updateStatus thì không, nên chỉ xuất hiện khi có.
            'order' => $this->whenLoaded('order', fn () => $this->order
                ? OrderResource::make($this->order)
                : null),
        ];
    }
}
