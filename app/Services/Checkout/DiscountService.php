<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\Discount;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Applies the existing discount schema conservatively.
 *
 * Only the two supported types are honoured (percentage/fixed). Anything else
 * is rejected explicitly rather than silently ignored, because a coupon that
 * "looks applied" but is not is worse than a visible error.
 */
final class DiscountService
{
    /**
     * Lock the coupon row and re-check eligibility inside the order transaction.
     *
     * Holding the row lock from here until the order + redemption commit is what
     * makes `usage_limit` safe: two carts racing for the last redemption
     * serialize on this lock and the loser sees the updated count.
     *
     * @throws CheckoutException
     */
    public function resolveLocked(?string $code, int $subtotalDong): ?array
    {
        $code = $code === null ? null : trim($code);

        if ($code === null || $code === '') {
            return null;
        }

        $exists = Discount::query()->where('code', $code)->lockForUpdate()->first();

        if ($exists === null) {
            throw new CheckoutException('discount_unknown', "Mã giảm giá \"{$code}\" không tồn tại.");
        }

        return $this->resolve($code, $subtotalDong);
    }

    /**
     * Resolve a coupon code into a discount snapshot for the given subtotal.
     *
     * @throws CheckoutException when the code is unknown, disabled or not applicable.
     */
    public function resolve(?string $code, int $subtotalDong): ?array
    {
        $code = $code === null ? null : trim($code);

        if ($code === null || $code === '') {
            return null;
        }

        $discount = Discount::query()->where('code', $code)->first();

        if ($discount === null) {
            throw new CheckoutException('discount_unknown', "Mã giảm giá \"{$code}\" không tồn tại.");
        }

        if (! in_array($discount->type, ['percentage', 'fixed'], true)) {
            throw new CheckoutException('discount_unsupported_type', "Mã giảm giá \"{$code}\" dùng loại không được hỗ trợ.");
        }

        $now = now();

        if ($discount->start_date !== null && $discount->start_date->isFuture()) {
            throw new CheckoutException('discount_not_started', "Mã giảm giá \"{$code}\" chưa bắt đầu.");
        }

        if ($discount->end_date !== null && $discount->end_date->isPast()) {
            throw new CheckoutException('discount_expired', "Mã giảm giá \"{$code}\" đã hết hạn.");
        }

        $minimum = $discount->min_requirement === null
            ? 0
            : Money::centsToDong(Money::toCents($discount->min_requirement));

        if ($subtotalDong < $minimum) {
            throw new CheckoutException(
                'discount_minimum_not_met',
                "Đơn hàng chưa đạt giá trị tối thiểu để dùng mã \"{$code}\".",
            );
        }

        if ($discount->usage_limit !== null) {
            $used = DB::table('discount_redemptions')->where('discount_id', $discount->id)->count();

            if ($used >= $discount->usage_limit) {
                throw new CheckoutException('discount_usage_limit_reached', "Mã giảm giá \"{$code}\" đã hết lượt sử dụng.");
            }
        }

        $valueCents = Money::toCents($discount->value);

        $amountDong = $discount->type === 'percentage'
            ? self::percentageOf($subtotalDong, $valueCents)
            : Money::centsToDong($valueCents);

        // A fixed amount can never exceed the goods total (no negative basket).
        $amountDong = max(0, min($amountDong, $subtotalDong));

        return [
            'discount_id' => $discount->id,
            'code' => $discount->code,
            'type' => $discount->type,
            'value' => (string) $discount->value,
            'amount_dong' => $amountDong,
            'usage_limit' => $discount->usage_limit,
            'used_before' => $discount->usage_limit === null
                ? null
                : DB::table('discount_redemptions')->where('discount_id', $discount->id)->count(),
            'resolved_at' => $now->toIso8601String(),
        ];
    }

    /**
     * `discounts.value` is decimal(10,2) holding a percentage, so its hundredths
     * are already basis points: 10.00 -> 1000 bps, 100.00 -> 10000 bps,
     * 12.50 -> 1250 bps. No extra scaling is needed or allowed.
     */
    public static function percentageOf(int $subtotalDong, int $valueCents): int
    {
        if ($valueCents <= 0) {
            return 0;
        }

        if ($valueCents > 10000) {
            throw new CheckoutException('discount_percentage_invalid', 'Phần trăm giảm giá không hợp lệ.');
        }

        return intdiv($subtotalDong * $valueCents + 5000, 10000);
    }
}
