<?php

namespace App\Services\SitePage;

use Illuminate\Validation\ValidationException;

final class SitePageMedia
{
    /**
     * @return array<int, int>
     */
    public static function collectIds(mixed $value): array
    {
        $ids = [];
        self::collect($value, $ids);

        return $ids;
    }

    private static function collect(mixed $value, array &$ids): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === 'mediaId') {
                if (! is_int($item) || $item <= 0) {
                    throw ValidationException::withMessages(['data' => ['mediaId phải là số nguyên dương.']]);
                }

                $ids[] = $item;

                continue;
            }

            self::collect($item, $ids);
        }
    }
}
