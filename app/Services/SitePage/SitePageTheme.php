<?php

namespace App\Services\SitePage;

use Illuminate\Validation\ValidationException;

class SitePageTheme
{
    public const KEYS = ['primary', 'accent', 'background', 'surface', 'foreground'];

    public const HEX_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    public const DEFAULTS = [
        'background' => '#f7f8fa',
        'surface' => '#ffffff',
        'foreground' => '#0f172a',
    ];

    public const MIN_TEXT_CONTRAST = 4.5;

    public static function normalize(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $theme = [];

        foreach (self::KEYS as $key) {
            $color = $value[$key] ?? null;

            if (is_string($color) && preg_match(self::HEX_PATTERN, $color) === 1) {
                $theme[$key] = $color;
            }
        }

        return $theme === [] ? null : $theme;
    }

    /**
     * Effective foreground/background pairs a visitor actually sees, with
     * omitted tokens filled from DEFAULTS. Returns [] when there is no theme.
     *
     * @return array<int, array{label: string, pair: array{0: string, 1: string}, ratio: float}>
     */
    public static function contrastFailures(mixed $value): array
    {
        $theme = self::normalize($value);

        if ($theme === null) {
            return [];
        }

        $foreground = $theme['foreground'] ?? self::DEFAULTS['foreground'];
        $pairs = [
            'Màu chữ / Nền trang' => [$foreground, $theme['background'] ?? self::DEFAULTS['background']],
            'Màu chữ / Nền thẻ' => [$foreground, $theme['surface'] ?? self::DEFAULTS['surface']],
        ];

        $failures = [];

        foreach ($pairs as $label => [$foregroundColor, $backgroundColor]) {
            $ratio = self::contrastRatio($foregroundColor, $backgroundColor);

            if ($ratio < self::MIN_TEXT_CONTRAST) {
                $failures[] = ['label' => $label, 'pair' => [$foregroundColor, $backgroundColor], 'ratio' => $ratio];
            }
        }

        return $failures;
    }

    public static function contrastRatio(string $a, string $b): float
    {
        $first = self::luminance($a);
        $second = self::luminance($b);

        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $value = ltrim($hex, '#');

        $channels = [
            hexdec(substr($value, 0, 2)),
            hexdec(substr($value, 2, 2)),
            hexdec(substr($value, 4, 2)),
        ];

        [$r, $g, $b] = array_map(static function (int $channel): float {
            $normalized = $channel / 255;

            return $normalized <= 0.03928
                ? $normalized / 12.92
                : (($normalized + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public static function assertValid(mixed $value): void
    {
        if ($value === null || $value === []) {
            return;
        }

        if (! is_array($value) || array_is_list($value)) {
            throw ValidationException::withMessages([
                'data.root.props.theme' => ['Bảng màu cửa hàng phải là một object.'],
            ]);
        }

        foreach ($value as $key => $color) {
            if (! in_array($key, self::KEYS, true)) {
                throw ValidationException::withMessages([
                    'data.root.props.theme' => ['Khóa màu không hợp lệ: '.$key],
                ]);
            }

            if (! is_string($color) || preg_match(self::HEX_PATTERN, $color) !== 1) {
                throw ValidationException::withMessages([
                    'data.root.props.theme' => ['Màu '.$key.' phải có dạng #RRGGBB.'],
                ]);
            }
        }
    }
}
