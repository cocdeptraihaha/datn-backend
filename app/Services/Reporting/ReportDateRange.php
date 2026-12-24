<?php

namespace App\Services\Reporting;

use App\Support\LocalDateBounds;
use Carbon\CarbonImmutable;

/**
 * Shared inclusive Vietnam calendar date range validation and previous-period
 * resolution for the merchant dashboard and merchant AI reports.
 */
final class ReportDateRange
{
    public const MIN_DATE = '1900-01-01';

    public const MAX_DATE = '2100-12-31';

    public const MAX_RANGE_DAYS = 3660;

    public const MAX_BUCKETS = 3660;

    /** @var array<int, string> */
    public const GROUP_BY = ['day', 'month', 'quarter', 'year'];

    public static function isValidDate(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    public static function bucketCount(string $from, string $to, string $groupBy): int
    {
        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);

        return match ($groupBy) {
            'month' => (($toDate->year - $fromDate->year) * 12) + ($toDate->month - $fromDate->month) + 1,
            'quarter' => ((($toDate->year - $fromDate->year) * 4) + intdiv($toDate->month - 1, 3) - intdiv($fromDate->month - 1, 3)) + 1,
            'year' => $toDate->year - $fromDate->year + 1,
            default => (int) $fromDate->diffInDays($toDate) + 1,
        };
    }

    public static function assertSupported(string $from, string $to, string $groupBy = 'day'): void
    {
        if (! self::isValidDate($from) || ! self::isValidDate($to) || $from > $to) {
            throw new \InvalidArgumentException('Khoảng ngày báo cáo không hợp lệ.');
        }

        if (! in_array($groupBy, self::GROUP_BY, true)) {
            throw new \InvalidArgumentException('Cách nhóm báo cáo không hợp lệ.');
        }

        if ($from < self::MIN_DATE || $to > self::MAX_DATE) {
            throw new \InvalidArgumentException('Ngày báo cáo phải nằm trong khoảng từ 01/01/1900 đến 31/12/2100.');
        }

        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);
        $days = (int) $fromDate->diffInDays($toDate) + 1;

        if ($days > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException('Khoảng ngày báo cáo vượt quá giới hạn '.self::MAX_RANGE_DAYS.' ngày.');
        }

        if (self::bucketCount($from, $to, $groupBy) > self::MAX_BUCKETS) {
            throw new \InvalidArgumentException('Số mốc báo cáo vượt quá giới hạn '.self::MAX_BUCKETS.' mốc.');
        }
    }

    public static function isSupported(string $from, string $to, string $groupBy = 'day'): bool
    {
        try {
            self::assertSupported($from, $to, $groupBy);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array{from: string, to: string, days: int, label: string, previous_from: string, previous_to: string, previous_label: string, start: string, end: string, prev_start: string, prev_end: string}
     */
    public static function resolve(string $from, string $to, string $groupBy = 'day'): array
    {
        self::assertSupported($from, $to, $groupBy);

        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);
        $days = (int) $fromDate->diffInDays($toDate) + 1;
        $previous = self::previous($from, $to);

        return [
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'label' => self::formatRangeLabel($from, $to),
            'previous_from' => $previous['from'],
            'previous_to' => $previous['to'],
            'previous_label' => self::formatRangeLabel($previous['from'], $previous['to']),
            'start' => LocalDateBounds::startOfDayUtc($from),
            'end' => LocalDateBounds::nextDayStartUtc($to),
            'prev_start' => LocalDateBounds::startOfDayUtc($previous['from']),
            'prev_end' => LocalDateBounds::nextDayStartUtc($previous['to']),
        ];
    }

    /**
     * Full calendar months, quarters and years compare with the previous
     * calendar unit (including leap-year February). Every other inclusive date
     * range keeps an immediately preceding range of the same number of days.
     *
     * @return array{from: string, to: string}
     */
    public static function previous(string $from, string $to): array
    {
        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);
        $days = (int) $fromDate->diffInDays($toDate) + 1;

        if (self::isFullCalendarMonth($fromDate, $toDate)) {
            $prevStart = $fromDate->subMonthNoOverflow()->startOfMonth();
            $prevEnd = $fromDate->subDay();
        } elseif (self::isFullCalendarQuarter($fromDate, $toDate)) {
            $prevStart = $fromDate->subMonthsNoOverflow(3)->startOfMonth();
            $prevEnd = $fromDate->subDay();
        } elseif (self::isFullCalendarYear($fromDate, $toDate)) {
            $prevStart = $fromDate->subYearNoOverflow()->startOfYear();
            $prevEnd = $fromDate->subDay();
        } else {
            $prevEnd = $fromDate->subDay();
            $prevStart = $prevEnd->subDays($days - 1);
        }

        return [
            'from' => $prevStart->format('Y-m-d'),
            'to' => $prevEnd->format('Y-m-d'),
        ];
    }

    public static function formatRangeLabel(string $from, string $to): string
    {
        $fromLabel = self::formatDateLabel($from);
        $toLabel = self::formatDateLabel($to);

        return $from === $to ? $fromLabel : $fromLabel.' – '.$toLabel;
    }

    private static function isFullCalendarMonth(CarbonImmutable $fromDate, CarbonImmutable $toDate): bool
    {
        return $fromDate->day === 1
            && $toDate->year === $fromDate->year
            && $toDate->month === $fromDate->month
            && $toDate->day === $toDate->daysInMonth;
    }

    private static function isFullCalendarQuarter(CarbonImmutable $fromDate, CarbonImmutable $toDate): bool
    {
        return $fromDate->day === 1
            && in_array($fromDate->month, [1, 4, 7, 10], true)
            && $toDate->year === $fromDate->year
            && $toDate->month === $fromDate->month + 2
            && $toDate->day === $toDate->daysInMonth;
    }

    private static function isFullCalendarYear(CarbonImmutable $fromDate, CarbonImmutable $toDate): bool
    {
        return $fromDate->month === 1
            && $fromDate->day === 1
            && $toDate->year === $fromDate->year
            && $toDate->month === 12
            && $toDate->day === $toDate->daysInMonth;
    }

    private static function parseDate(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, LocalDateBounds::TIMEZONE)->startOfDay();
    }

    private static function formatDateLabel(string $date): string
    {
        [$year, $month, $day] = explode('-', $date);

        return $day.'/'.$month.'/'.$year;
    }
}
