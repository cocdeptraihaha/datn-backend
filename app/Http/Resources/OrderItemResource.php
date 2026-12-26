<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use App\Models\ProductImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    protected ?int $returnableQuantity = null;

    protected bool $includeImageUrl = false;

    public function withReturnableQuantity(int $quantity): self
    {
        $this->returnableQuantity = $quantity;

        return $this;
    }

    public function withImageUrl(): self
    {
        $this->includeImageUrl = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'variant_id' => $this->variant_id,
            'product_name' => $this->product_name,
            'variant_title' => $this->variant_title,
            'sku' => $this->sku,
            'price' => $this->price,
            'quantity' => $this->quantity,
            'total' => $this->total,
            'options_snapshot' => $this->options_snapshot,
            'image_url' => $this->when($this->includeImageUrl, fn () => $this->currentImageUrl()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'returnable_quantity' => $this->when(
                $this->returnableQuantity !== null,
                fn () => (int) $this->returnableQuantity,
            ),
        ];
    }

    // Orders do not store an image snapshot. Display only a related, current
    // tenant catalog image, never infer an image from a historical name/SKU.
    private function currentImageUrl(): ?string
    {
        if (! $this->relationLoaded('variant') || ! $this->variant?->relationLoaded('product')) {
            return null;
        }

        $product = $this->variant->product;
        if (! $product?->relationLoaded('images')) {
            return null;
        }

        $images = $product->images;
        $candidates = $images->filter(fn (ProductImage $image): bool => (int) $image->variant_id === (int) $this->variant_id)
            ->concat($images->filter(fn (ProductImage $image): bool => $image->is_thumbnail))
            ->concat($images->whereNull('variant_id'));

        foreach ($candidates as $image) {
            if (! $image->relationLoaded('media') || ! $image->media) {
                continue;
            }

            $media = $image->media;
            $url = trim((string) $media->url);
            if (! str_starts_with((string) $media->mime_type, 'image/') || $url === '') {
                continue;
            }

            // Storage-generated absolute HTTP(S) or rooted local paths only.
            if (preg_match('~^https?://[^/\\s]+~i', $url) || (str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_contains($url, '\\'))) {
                return $url;
            }
        }

        return null;
    }
}
