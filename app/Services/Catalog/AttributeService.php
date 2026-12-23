<?php

namespace App\Services\Catalog;

use App\Models\AttributeValue;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class AttributeService
{
    public function valueInUse(AttributeValue $value): bool
    {
        return VariantAttributeValue::query()
            ->where('attribute_value_id', $value->id)
            ->exists();
    }

    public function attributeInUse(int $attributeId): bool
    {
        return VariantAttributeValue::query()
            ->where('attribute_id', $attributeId)
            ->orWhereIn(
                'attribute_value_id',
                AttributeValue::query()
                    ->where('attribute_id', $attributeId)
                    ->select('id'),
            )
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateValue(int $valueId, array $validated): AttributeValue
    {
        DB::transaction(function () use ($valueId, $validated): void {
            $value = AttributeValue::query()->lockForUpdate()->findOrFail($valueId);

            $oldValue = (string) $value->value;
            $oldLabel = $value->label;
            $attribute = $value->attribute;

            $value->fill(Arr::only($validated, ['value', 'label', 'color_code']));
            $value->save();

            if (! $value->wasChanged('value', 'label') || $attribute === null) {
                return;
            }

            $newValue = (string) $value->value;
            $newLabel = $value->label;
            $display = ($newLabel !== null && $newLabel !== '') ? (string) $newLabel : $newValue;
            $oldDisplay = ($oldLabel !== null && $oldLabel !== '') ? (string) $oldLabel : $oldValue;

            $variantIds = VariantAttributeValue::query()
                ->where('attribute_value_id', $value->id)
                ->pluck('variant_id')
                ->unique()
                ->values();

            if ($variantIds->isEmpty()) {
                return;
            }

            $variants = ProductVariant::query()
                ->whereIn('id', $variantIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($variants as $variant) {
                $summary = is_array($variant->options_summary) ? $variant->options_summary : [];
                $current = $summary[$attribute->code] ?? null;

                $replacement = match (true) {
                    $current === $oldValue => $newValue,
                    $current === $oldDisplay => $display,
                    default => $display,
                };

                if ($current === $replacement) {
                    continue;
                }

                $summary[$attribute->code] = $replacement;
                $variant->update(['options_summary' => $summary]);
            }
        });

        StorefrontCache::invalidate();

        return AttributeValue::query()->withProductsCount()->findOrFail($valueId);
    }
}
