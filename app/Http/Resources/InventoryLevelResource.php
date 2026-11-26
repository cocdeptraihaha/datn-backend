<?php

namespace App\Http\Resources;

use App\Models\InventoryLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InventoryLevel
 */
class InventoryLevelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'location_id' => $this->location_id,
            'variant_id' => $this->variant_id,
            'on_hand' => $this->on_hand,
            'committed' => $this->committed,
            'available' => $this->available,
            'incoming' => $this->incoming,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'location' => LocationResource::make($this->whenLoaded('location')),
            'variant' => $this->whenLoaded('variant', fn () => $this->variant
                ? ProductVariantSummaryResource::make($this->variant)
                : null),
        ];
    }
}
