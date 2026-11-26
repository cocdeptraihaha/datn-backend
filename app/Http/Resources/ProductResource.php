<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'brand' => $this->brand,
            'base_price' => $this->base_price,
            'specs' => $this->specs,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Mỗi quan hệ chỉ xuất hiện khi call site đã eager-load.
            'category' => $this->whenLoaded('category', fn () => $this->category
                ? CategoryResource::make($this->category)
                : null),
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
            // `thumbnail` là quan hệ hasOne lọc is_thumbnail=true: có thể null
            // nhưng key vẫn phải xuất hiện khi đã load.
            'thumbnail' => $this->whenLoaded('thumbnail', fn () => $this->thumbnail
                ? ProductImageResource::make($this->thumbnail)
                : null),
            'variants' => ProductVariantResource::collection($this->whenLoaded('variants')),
        ];
    }
}
