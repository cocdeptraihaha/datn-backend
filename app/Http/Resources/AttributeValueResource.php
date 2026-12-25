<?php

namespace App\Http\Resources;

use App\Models\AttributeValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AttributeValue
 */
class AttributeValueResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'attribute_id' => $this->attribute_id,
            'value' => $this->value,
            'label' => $this->label,
            'color_code' => $this->color_code,
            'products_count' => $this->when(
                array_key_exists('products_count', $this->resource->getAttributes()),
                fn () => (int) $this->resource->getAttribute('products_count'),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'attribute' => $this->whenLoaded('attribute', fn () => $this->attribute
                ? [
                    'id' => $this->attribute->id,
                    'name' => $this->attribute->name,
                    'code' => $this->attribute->code,
                    'type' => $this->attribute->type,
                ]
                : null),
        ];
    }
}
