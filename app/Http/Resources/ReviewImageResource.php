<?php

namespace App\Http\Resources;

use App\Models\ReviewImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ReviewImage chỉ có ý nghĩa qua `media`, nên resource luôn nhúng media khi
 * call site đã eager-load `images.media` (tất cả endpoint review đều làm vậy).
 *
 * @mixin ReviewImage
 */
class ReviewImageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'review_id' => $this->review_id,
            'media_id' => $this->media_id,
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'media' => $this->whenLoaded('media', fn () => $this->media
                ? MediaResource::make($this->media)
                : null),
        ];
    }
}
