<?php

namespace App\Http\Resources;

use App\Models\Attribute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Attribute
 */
class AttributeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Chỉ xuất hiện khi call site đã eager-load; mọi endpoint hiện tại
            // đều load `values` nên frontend luôn nhận được mảng này.
            'values' => AttributeValueResource::collection($this->whenLoaded('values')),
        ];
    }
}
