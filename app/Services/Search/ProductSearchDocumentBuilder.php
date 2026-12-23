<?php

namespace App\Services\Search;

use App\Models\Product;

class ProductSearchDocumentBuilder
{
    private const MAX_CHARACTERS = 1200;

    private const FORBIDDEN_SPEC_KEYS = [
        'id',
        'product_id',
        'variant_id',
        'price',
        'base_price',
        'sale_price',
        'compare_at_price',
        'promo_price',
        'discount_price',
        'stock',
        'stock_quantity',
        'quantity',
        'sold',
        'sold_count',
        'image',
        'image_url',
        'thumbnail',
        'thumbnail_url',
        'url',
        'created_at',
        'updated_at',
        'embedded_at',
        'gia',
        'gia_ban',
        'gia_khuyen_mai',
        'so_luong',
        'ton_kho',
        'da_ban',
        'hinh_anh',
        'thoi_gian_cap_nhat',
    ];

    public function build(Product $product): string
    {
        $segments = [];
        $seen = [];

        $addLine = function (string $label, string $value) use (&$segments, &$seen): void {
            $normalized = $this->normalizeUniqueText($value, $seen);

            if ($normalized === null) {
                return;
            }

            $segments[] = $label.': '.$normalized;
        };

        $addLine('Tên sản phẩm', (string) $product->name);
        $addLine('Danh mục', $this->categoryName($product));
        $addLine('Thương hiệu', (string) ($product->brand ?? ''));
        $addLine('Mô tả', (string) ($product->description ?? ''));

        $specParts = [];

        foreach ($this->specPairs($product->specs) as $key => $value) {
            $normalized = $this->normalizeText($value);

            if ($normalized === '') {
                continue;
            }

            $valueKey = mb_strtolower($normalized);

            if (isset($seen[$valueKey])) {
                continue;
            }

            $seen[$valueKey] = true;
            $label = $this->normalizeText($key);
            $specParts[] = ($label !== '' ? $label.': ' : '').$normalized;
        }

        if ($specParts !== []) {
            $segments[] = 'Thông số: '.implode('; ', $specParts);
        }

        $attributeParts = $this->variantAttributes($product, $seen);

        if ($attributeParts !== []) {
            $segments[] = 'Thuộc tính: '.implode('; ', $attributeParts);
        }

        return $this->limit(implode("\n", $segments));
    }

    public function hash(Product $product): string
    {
        return hash('sha256', $this->build($product));
    }

    private function categoryName(Product $product): string
    {
        if ($product->relationLoaded('category')) {
            return (string) ($product->category?->name ?? '');
        }

        if (! $product->exists || $product->category_id === null) {
            return '';
        }

        return (string) ($product->category()->value('name') ?? '');
    }

    /**
     * @return array<string, string>
     */
    private function specPairs(mixed $specs): array
    {
        if (is_string($specs)) {
            $decoded = json_decode($specs, true);
            $specs = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($specs)) {
            return [];
        }

        $pairs = [];
        $this->flattenSpecs($specs, '', $pairs);
        ksort($pairs, SORT_STRING);

        return $pairs;
    }

    /**
     * @param  array<mixed>  $specs
     * @param  array<string, string>  $pairs
     */
    private function flattenSpecs(array $specs, string $prefix, array &$pairs): void
    {
        foreach ($specs as $key => $value) {
            $keyText = $this->normalizeText(is_string($key) ? $key : '');
            $fullKey = match (true) {
                $prefix !== '' && $keyText !== '' => $prefix.' '.$keyText,
                $prefix !== '' => $prefix,
                default => $keyText,
            };

            if (is_array($value)) {
                $this->flattenSpecs($value, $fullKey, $pairs);

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $normalized = $this->normalizeText((string) $value);

            if ($normalized === '' || $this->isForbiddenSpecKey($fullKey)) {
                continue;
            }

            $pairs[$fullKey !== '' ? $fullKey : 'Thông tin'] = $normalized;
        }
    }

    private function isForbiddenSpecKey(string $key): bool
    {
        $normalized = str_replace([' ', '-'], '_', mb_strtolower($this->normalizeText($key)));

        return in_array($normalized, self::FORBIDDEN_SPEC_KEYS, true)
            || str_starts_with($normalized, 'image_')
            || str_ends_with($normalized, '_url')
            || str_contains($normalized, 'thumbnail')
            || str_contains($normalized, 'price')
            || str_contains($normalized, 'stock')
            || str_contains($normalized, 'sold');
    }

    /**
     * @param  array<string, bool>  $seen
     * @return array<int, string>
     */
    private function variantAttributes(Product $product, array &$seen): array
    {
        if (! $product->exists) {
            return [];
        }

        $variants = $product->variants()
            ->where('is_active', true)
            ->with(['attributeValues.attribute'])
            ->orderBy('id')
            ->get();

        $attributes = [];

        foreach ($variants as $variant) {
            if ($variant->attributeValues->isNotEmpty()) {
                foreach ($variant->attributeValues as $attributeValue) {
                    $attributeName = $this->normalizeText((string) ($attributeValue->attribute?->name ?? ''));
                    $label = $this->normalizeText((string) ($attributeValue->label ?? ''));
                    $value = $this->normalizeText((string) ($attributeValue->value ?? ''));
                    $this->addAttributeValue($attributes, $attributeName, $label !== '' ? $label : $value, $seen);
                }

                continue;
            }

            $options = $variant->options_summary;

            if (! is_array($options)) {
                continue;
            }

            foreach ($options as $optionKey => $optionValue) {
                if (! is_scalar($optionValue)) {
                    continue;
                }

                $attributeName = $this->normalizeText(is_string($optionKey) ? $optionKey : '');
                $this->addAttributeValue($attributes, $attributeName, (string) $optionValue, $seen);
            }
        }

        ksort($attributes, SORT_STRING);
        $parts = [];

        foreach ($attributes as $name => $values) {
            sort($values, SORT_STRING);
            $label = $name !== '' ? $name : 'Thuộc tính';
            $parts[] = $label.': '.implode(', ', $values);
        }

        return $parts;
    }

    /**
     * @param  array<string, array<int, string>>  $attributes
     * @param  array<string, bool>  $seen
     */
    private function addAttributeValue(array &$attributes, string $name, string $value, array &$seen): void
    {
        $normalized = $this->normalizeUniqueText($value, $seen);

        if ($normalized === null) {
            return;
        }

        $attributes[$name][] = $normalized;
    }

    /**
     * @param  array<string, bool>  $seen
     */
    private function normalizeUniqueText(string $value, array &$seen): ?string
    {
        $normalized = $this->normalizeText($value);

        if ($normalized === '') {
            return null;
        }

        $key = mb_strtolower($normalized);

        if (isset($seen[$key])) {
            return null;
        }

        $seen[$key] = true;

        return $normalized;
    }

    private function normalizeText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tagless = preg_replace('/<[^>]*>/u', ' ', $decoded) ?? $decoded;
        $stripped = strip_tags($tagless);
        $withoutUrls = preg_replace('~https?://\S+~iu', ' ', $stripped) ?? $stripped;
        $withoutControl = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $withoutUrls) ?? $withoutUrls;
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $withoutControl) ?? $withoutControl;

        return trim($collapsed);
    }

    private function limit(string $document): string
    {
        if (mb_strlen($document) <= self::MAX_CHARACTERS) {
            return $document;
        }

        $truncated = mb_substr($document, 0, self::MAX_CHARACTERS);
        $lastSpace = mb_strrpos($truncated, ' ');

        if ($lastSpace !== false && $lastSpace > 0) {
            $truncated = mb_substr($truncated, 0, $lastSpace);
        }

        return rtrim($truncated);
    }
}
