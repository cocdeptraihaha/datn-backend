<?php

namespace App\Services\Search;

class SearchQueryNormalizer
{
    public const MAX_QUERY_LENGTH = 255;

    public const MAX_TOKENS = 20;

    /** @var array<string, string>|null */
    private ?array $charMap = null;

    public function normalize(string $query): array
    {
        $raw = trim($query);

        if (mb_strlen($raw) > self::MAX_QUERY_LENGTH) {
            $raw = mb_substr($raw, 0, self::MAX_QUERY_LENGTH);
        }

        $collapsed = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
        $normalized = mb_strtolower($collapsed);
        $ascii = trim($this->toAscii($collapsed));
        $tokens = $ascii === ''
            ? []
            : array_slice(
                array_values(array_filter(explode(' ', $ascii), static fn (string $token): bool => $token !== '')),
                0,
                self::MAX_TOKENS,
            );

        return [
            'raw' => $raw,
            'normalized' => $normalized,
            'ascii' => $ascii,
            'tokens' => $tokens,
        ];
    }

    public function toAscii(string $value): string
    {
        $withoutMarks = preg_replace('/\p{Mn}+/u', '', $value) ?? $value;

        return strtr(mb_strtolower($withoutMarks), $this->map());
    }

    public function map(): array
    {
        if ($this->charMap !== null) {
            return $this->charMap;
        }

        $groups = [
            'a' => ['a', 'á', 'à', 'ả', 'ã', 'ạ', 'ă', 'ắ', 'ằ', 'ẳ', 'ẵ', 'ặ', 'â', 'ấ', 'ầ', 'ẩ', 'ẫ', 'ậ'],
            'e' => ['e', 'é', 'è', 'ẻ', 'ẽ', 'ẹ', 'ê', 'ế', 'ề', 'ể', 'ễ', 'ệ'],
            'i' => ['i', 'í', 'ì', 'ỉ', 'ĩ', 'ị'],
            'o' => ['o', 'ó', 'ò', 'ỏ', 'õ', 'ọ', 'ô', 'ố', 'ồ', 'ổ', 'ỗ', 'ộ', 'ơ', 'ớ', 'ờ', 'ở', 'ỡ', 'ợ'],
            'u' => ['u', 'ú', 'ù', 'ủ', 'ũ', 'ụ', 'ư', 'ứ', 'ừ', 'ử', 'ữ', 'ự'],
            'y' => ['y', 'ý', 'ỳ', 'ỷ', 'ỹ', 'ỵ'],
            'd' => ['d', 'đ'],
        ];

        $map = [
            "\u{0300}" => '',
            "\u{0301}" => '',
            "\u{0303}" => '',
            "\u{0309}" => '',
            "\u{0323}" => '',
            "\u{0302}" => '',
            "\u{0306}" => '',
            "\u{031B}" => '',
        ];

        foreach ($groups as $ascii => $chars) {
            $asciiUpper = mb_strtoupper($ascii);

            foreach ($chars as $char) {
                if ($char !== $ascii) {
                    $map[$char] = $ascii;
                }

                $upper = mb_strtoupper($char);

                if ($upper !== $char && $upper !== $asciiUpper && $upper !== $ascii) {
                    $map[$upper] = $ascii;
                }
            }
        }

        return $this->charMap = $map;
    }
}
