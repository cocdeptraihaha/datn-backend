<?php

namespace App\Http\Resources;

use App\Models\InventoryMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InventoryMovement
 */
class InventoryMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $knownAction = in_array($this->action_type, InventoryMovement::ACTION_TYPES, true);

        return [
            'id' => $this->id,
            'location_id' => $this->location_id,
            'variant_id' => $this->variant_id,
            'quantity_delta' => $this->quantity_delta,
            'balance_before' => $knownAction ? $this->balance_after - $this->quantity_delta : null,
            'balance_after' => $this->balance_after,
            'action_type' => $knownAction ? $this->action_type : 'other',
            'created_at' => $this->created_at?->toIso8601String(),
            'location' => $this->whenLoaded('location', fn () => [
                'id' => $this->location->id,
                'name' => $this->location->name,
            ]),
            'variant' => $this->whenLoaded('variant', fn () => [
                'id' => $this->variant->id,
                'sku' => $this->variant->sku,
                'product_id' => $this->variant->product_id,
                'product_name' => $this->variant->relationLoaded('product')
                    ? $this->variant->product?->name
                    : null,
            ]),
            'reference' => $this->safeReference(),
        ];
    }

    /**
     * Manual adjustment reasons are free text and may contain personal data.
     * Only expose known system references; never expose actor IDs or raw notes.
     */
    private function safeReference(): ?array
    {
        if ($this->reference_type === 'after_sale_request'
            && is_string($this->reference_id)
            && preg_match('/\A[0-9]{1,19}\z/', $this->reference_id) === 1) {
            return ['kind' => 'after_sale_request', 'id' => $this->reference_id];
        }

        if (in_array($this->reference_type, ['demo_seed', 'legacy_stock_quantity'], true)) {
            return ['kind' => $this->reference_type, 'id' => null];
        }

        return null;
    }
}
