<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact VND arithmetic for checkout.
 *
 * Tenant databases store money as decimal(14,2). For VND those two decimals
 * are a legacy storage artefact ("hundredths of a đồng"), not a real subunit.
 * Calculations therefore run in integer "cents" and only collapse to whole
 * đồng when a line/total is allocated, so totals cannot drift from float math.
 */
final class Money
{
    public const SCALE = 100;

    public static function toCents(string|int|float|null $value): int
    {
        if ($value === null) {
            return 0;
        }

        $string = trim((string) $value);

        if ($string === '') {
            return 0;
        }

        if (! preg_match('/\A(-?)(\d+)(?:\.(\d{1,6}))?\z/', $string, $matches)) {
            throw new InvalidArgumentException("Invalid money value [{$string}].");
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $whole = (int) $matches[2];
        $fraction = str_pad($matches[3] ?? '', 6, '0');
        $cents = $whole * self::SCALE + (int) substr($fraction, 0, 2);

        if ((int) substr($fraction, 2) >= 5000) {
            $cents++;
        }

        return $sign * $cents;
    }

    public static function centsToDong(int $cents): int
    {
        return $cents >= 0
            ? intdiv($cents + 50, self::SCALE)
            : -intdiv(-$cents + 50, self::SCALE);
    }

    /**
     * Split a rounded total across lines with the largest-remainder method.
     *
     * @param  array<int, int>  $lineCents
     * @return array<int, int>
     */
    public static function allocate(int $totalDong, array $lineCents): array
    {
        $allocated = [];

        foreach ($lineCents as $index => $cents) {
            $allocated[$index] = intdiv($cents, self::SCALE);
        }

        if ($allocated === []) {
            return $allocated;
        }

        $remaining = $totalDong - array_sum($allocated);

        if ($remaining === 0) {
            return $allocated;
        }

        $remainders = array_map(fn (int $cents): int => $cents % self::SCALE, $lineCents);
        $order = array_keys($allocated);

        usort($order, fn (int $a, int $b): int => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);

        $cursor = 0;
        $count = count($order);

        while ($remaining > 0) {
            $allocated[$order[$cursor % $count]]++;
            $remaining--;
            $cursor++;
        }

        while ($remaining < 0) {
            $allocated[$order[$cursor % $count]]--;
            $remaining++;
            $cursor++;
        }

        return $allocated;
    }

    /**
     * Render a whole-đồng amount in the legacy decimal(14,2) shape.
     */
    public static function toDecimal(int $dong): string
    {
        return sprintf('%s%d.00', $dong < 0 ? '-' : '', abs($dong));
    }
}
