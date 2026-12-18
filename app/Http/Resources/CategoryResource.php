<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'parent_id' => $this->parent_id,
            'media_id' => $this->media_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'media' => $this->whenLoaded('media', fn () => $this->media
                ? MediaResource::make($this->media)
                : null),
            'parent' => $this->whenLoaded('parent', fn () => $this->parent
                ? CategoryResource::make($this->parent)
                : null),
            'children' => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
