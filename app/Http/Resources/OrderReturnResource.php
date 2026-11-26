<?php

namespace App\Http\Resources;

use App\Models\OrderReturn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `images` là accessor append của model (đọc bảng media theo image_media_ids),
 * nên Resource phải khai báo lại — nếu không nó sẽ biến mất khỏi payload.
 *
 * @mixin OrderReturn
 */
class OrderReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'reason' => $this->reason,
            'status' => $this->status,
            'image_media_ids' => $this->image_media_ids,
            'images' => $this->images,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Chỉ có khi call site eager-load `order` (index và order show).
            'order' => $this->whenLoaded('order', fn () => $this->order
                ? OrderResource::make($this->order)
                : null),
        ];
    }
}
