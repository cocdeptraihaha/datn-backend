<?php

namespace App\Services\Platform;

use Illuminate\Validation\ValidationException;

final class PlanEntitlementConfig
{
    private const LIMIT_KEYS = [
        'products' => 'max_products',
        'staff' => 'max_staff',
        'storage_mb' => 'max_storage_mb',
        // These legacy resources are reporting-only, not commercial guards.
        'domains' => 'max_domains',
        'database_mb' => 'max_database_mb',
    ];

    /**
     * Preserve existing legacy metadata on an ordinary edit. New commercial
     * values are explicit nullable non-negative integers, never truncated
     * fractions or a silently coerced arbitrary key.
     *
     * @param  array<string, mixed>|null  $input
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public static function limits(?array $input, array $previous = [], bool $creating = false): array
    {
        $result = $previous;
        $seen = [];

        if ($input === null) {
            // An explicitly empty limit configuration preserves the documented
            // unlimited behavior for the three commercial quota fields.
            $input = ['max_products' => null, 'max_staff' => null, 'max_storage_mb' => null];
        }

        foreach ($input as $key => $value) {
            $canonical = self::LIMIT_KEYS[$key] ?? (in_array($key, self::LIMIT_KEYS, true) ? $key : null);
            if ($canonical === null) {
                if (! $creating && array_key_exists($key, $previous) && $previous[$key] === $value) {
                    continue;
                }

                throw ValidationException::withMessages(["limits.{$key}" => ['Hạn mức không được hỗ trợ.']]);
            }

            $normalized = self::limitValue($value, "limits.{$key}");

            if (array_key_exists($canonical, $seen) && $seen[$canonical] !== $normalized) {
                throw ValidationException::withMessages(["limits.{$key}" => ['Cùng một tài nguyên không thể có hai hạn mức khác nhau.']]);
            }

            $seen[$canonical] = $normalized;
            $result[$canonical] = $normalized;
            $alias = array_search($canonical, self::LIMIT_KEYS, true);
            if ($alias !== false) {
                unset($result[$alias]);
            }
        }

        if ($creating) {
            foreach (['max_products', 'max_staff', 'max_storage_mb'] as $key) {
                if (! array_key_exists($key, $result)) {
                    $result[$key] = null;
                }
            }
        }

        return $result;
    }

    private static function limitValue(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }

        if ((! is_int($value) && (! is_string($value) || ! preg_match('/^\d+$/D', $value)))
            || (float) $value < 0 || (float) $value > 2147483647) {
            throw ValidationException::withMessages([$field => ['Hạn mức phải là số nguyên không âm hoặc null (không giới hạn).']]);
        }

        return (int) $value;
    }

    /**
     * Legacy string lists and feature flags continue to work. Commercial AI
     * entitlements must be real booleans, not marketing text or a price.
     *
     * @param  array<int|string, mixed>|null  $input
     * @param  array<int|string, mixed>  $previous
     * @return array<int|string, mixed>
     */
    public static function features(?array $input, array $previous = []): array
    {
        $input ??= [];

        foreach ($input as $key => $value) {
            if (in_array($key, TenantEntitlementService::AI_FEATURES, true)) {
                if (! is_bool($value)) {
                    throw ValidationException::withMessages(["features.{$key}" => ['Quyền AI phải là boolean.']]);
                }

                continue;
            }

            if ($key === 'labels') {
                if (! is_array($value) || ! array_is_list($value) || count($value) > 100
                    || collect($value)->contains(fn ($label) => ! is_string($label) || mb_strlen($label) > 255)) {
                    throw ValidationException::withMessages(['features.labels' => ['Mô tả gói phải là danh sách chuỗi tối đa 255 ký tự mỗi mục.']]);
                }

                continue;
            }

            if (is_bool($value) || (is_string($value) && mb_strlen($value) <= 255)) {
                continue;
            }

            if (array_key_exists($key, $previous) && $previous[$key] === $value) {
                continue;
            }

            throw ValidationException::withMessages(["features.{$key}" => ['Cấu hình tính năng không hợp lệ.']]);
        }

        return $input;
    }
}
