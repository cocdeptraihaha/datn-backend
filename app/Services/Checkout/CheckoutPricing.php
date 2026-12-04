<?php

namespace App\Services\Checkout;

use App\Models\ProductVariant;
use App\Support\Money;

/**
 * Pure pricing maths for one checkout line.
 *
 * Line money stays in integer cents until allocation, so a subtotal is always
 * the sum of its allocated lines and never drifts from float multiplication.
 */
final class CheckoutPricing
{
    /**
     * @return array{unit_price_dong: int, line_cents: int, legacy_fraction_present: bool}
     */
    public static function priceLine(ProductVariant $variant, int $quantity): array
    {
        $unitCents = Money::toCents($variant->price);

        return [
            // Display unit price is the stored decimal rounded half-up to đồng.
            'unit_price_dong' => Money::centsToDong($unitCents),
            'line_cents' => $unitCents * $quantity,
            // Stored hundredths that are not a whole đồng are preserved honestly.
            'legacy_fraction_present' => $unitCents % Money::SCALE !== 0,
        ];
    }

    /**
     * Collapse line cents to whole đồng so the allocated lines sum to the total.
     *
     * @param  array<int, int>  $lineCents
     * @return array{total_dong: int, lines_dong: array<int, int>}
     */
    public static function allocateSubtotal(array $lineCents): array
    {
        $totalCents = array_sum($lineCents);
        $totalDong = Money::centsToDong($totalCents);

        return [
            'total_dong' => $totalDong,
            'lines_dong' => Money::allocate($totalDong, $lineCents),
        ];
    }

    /**
     * Spread a whole-đồng discount across the lines it applies to.
     *
     * Proportional to each line's gross total, largest remainder first, with
     * the line order as a stable tie-break. The result always sums exactly to
     * `$discountDong` and never exceeds any line's total.
     *
     * @param  array<int, int>  $lineTotalsDong
     * @return array<int, int>
     */
    public static function allocateDiscount(int $discountDong, array $lineTotalsDong): array
    {
        $allocated = array_fill_keys(array_keys($lineTotalsDong), 0);
        $basket = array_sum($lineTotalsDong);

        if ($discountDong <= 0 || $basket <= 0) {
            return $allocated;
        }

        $discountDong = min($discountDong, $basket);
        $fractions = [];
        $assigned = 0;

        foreach ($lineTotalsDong as $index => $lineTotal) {
            $exact = intdiv($lineTotal * $discountDong * 1000, $basket);
            $allocated[$index] = intdiv($exact, 1000);
            $fractions[$index] = $exact % 1000;
            $assigned += $allocated[$index];
        }

        $order = array_keys($allocated);
        usort($order, fn (int $a, int $b): int => $fractions[$b] <=> $fractions[$a] ?: $a <=> $b);

        $remaining = $discountDong - $assigned;
        $count = max(1, count($order));
        $cursor = 0;

        while ($remaining > 0) {
            $index = $order[$cursor % $count];

            if ($allocated[$index] < $lineTotalsDong[$index]) {
                $allocated[$index]++;
                $remaining--;
            }

            $cursor++;

            if ($cursor > $count * ($basket + 1)) {
                break;
            }
        }

        return $allocated;
    }
}
