<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class LocalDateBounds
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public static function isDateOnly(?string $value): bool
    {
        return $value !== null && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', trim($value)) === 1;
    }

    public static function startOfDayUtc(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', trim($date), self::TIMEZONE)
            ->utc()
            ->format('Y-m-d H:i:s');
    }

    public static function nextDayStartUtc(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', trim($date), self::TIMEZONE)
            ->addDay()
            ->utc()
            ->format('Y-m-d H:i:s');
    }

    public static function applyQueryBounds($query, string $column, ?string $from, ?string $to): void
    {
        if ($from !== null) {
            $query->where(
                $column,
                '>=',
                self::isDateOnly($from) ? self::startOfDayUtc($from) : self::utcInstant($from),
            );
        }

        if ($to !== null) {
            if (self::isDateOnly($to)) {
                $query->where($column, '<', self::nextDayStartUtc($to));
            } else {
                $query->where($column, '<=', self::utcInstant($to));
            }
        }
    }

    private static function utcInstant(string $value): string
    {
        return CarbonImmutable::parse(trim($value), 'UTC')
            ->utc()
            ->format('Y-m-d H:i:s');
    }
}
