<?php

namespace App\Http\Resources;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Plan là model central. `subscriptions_count` chỉ có khi call site dùng
 * withCount('subscriptions') (superadmin index/show/dashboard).
 *
 * @mixin Plan
 */
class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'price' => $this->price,
            'interval' => $this->interval,
            'limits' => $this->limits,
            'features' => $this->features,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'subscriptions_count' => $this->when(
                array_key_exists('subscriptions_count', $this->resource->getAttributes()),
                fn () => (int) $this->subscriptions_count,
            ),
            'trial_days' => $this->when(
                $request->boolean('extended'),
                fn () => (int) $this->trial_days,
            ),
        ];
    }
}
