<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\Customer;
use App\Models\Discount;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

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
    public function resolveLocked(?string $code, int $subtotalDong, ?Customer $customer = null, array $contact = []): ?array
    {
        $code = $code === null ? null : trim($code);

        if ($code === null || $code === '') {
            return null;
        }

        $exists = Discount::query()->where('code', $code)->lockForUpdate()->first();

        if ($exists === null) {
            throw new CheckoutException('discount_unknown', "Mã giảm giá \"{$code}\" không tồn tại.");
        }

        return $this->evaluate($exists, $subtotalDong, customer: $customer, contact: $contact);
    }

    /**
     * Resolve a coupon code into a discount snapshot for the given subtotal.
     *
     * @throws CheckoutException when the code is unknown, disabled or not applicable.
     */
    public function resolve(?string $code, int $subtotalDong, ?Customer $customer = null, array $contact = []): ?array
    {
        $code = $code === null ? null : trim($code);

        if ($code === null || $code === '') {
            return null;
        }

        $discount = Discount::query()->where('code', $code)->first();

        if ($discount === null) {
            throw new CheckoutException('discount_unknown', "Mã giảm giá \"{$code}\" không tồn tại.");
        }

        return $this->evaluate($discount, $subtotalDong, customer: $customer, contact: $contact);
    }

    /**
     * Only opted-in discounts from the active tenant are discoverable.
     * Evaluate actual integer VND savings, not the nominal rate/value. Equal
     * savings keep the lower ID so the suggestion is stable across requests.
     *
     * @return array{code: string, amount_dong: int}|null
     */
    public function bestPublicFor(int $subtotalDong, int $appliedDong = 0, ?Customer $customer = null, array $contact = []): ?array
    {
        $best = null;
        $minimumSaving = max(0, $appliedDong);
        if ($minimumSaving >= $subtotalDong) {
            return null;
        }

        $candidates = Discount::query()
            ->where('show_at_checkout', true)
            ->when(! $this->contactIsUsable($contact), fn ($query) => $query->whereNull('usage_limit_per_customer'))
            ->select('discounts.*')
            ->selectSub(DB::table('discount_redemptions')->selectRaw('COUNT(*)')
                ->whereColumn('discount_redemptions.discount_id', 'discounts.id'), 'redemption_count')
            ->lazyById(200);

        foreach ($candidates as $candidate) {
            // Legacy merchant codes longer than QuoteRequest allows cannot be applied.
            if (trim($candidate->code) !== $candidate->code || $candidate->code === '' || mb_strlen($candidate->code) > 64) {
                continue;
            }

            try {
                $snapshot = $this->evaluate($candidate, $subtotalDong, (int) $candidate->getAttribute('redemption_count'), $customer, $contact);
            } catch (CheckoutException|\InvalidArgumentException) {
                continue;
            }

            if ($snapshot['amount_dong'] > $minimumSaving) {
                $minimumSaving = $snapshot['amount_dong'];
                $best = ['code' => $candidate->code, 'amount_dong' => $minimumSaving];
                if ($minimumSaving === $subtotalDong) {
                    break;
                }
            }
        }

        return $best;
    }

    private function evaluate(Discount $discount, int $subtotalDong, ?int $used = null, ?Customer $customer = null, array $contact = []): array
    {
        $code = $discount->code;
        // Validate the actual persisted value before treating it as a supported discount type.
        $type = $discount->getAttributes()['type'] ?? null;
        if (! in_array($type, ['percentage', 'fixed'], true)) {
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
            $used ??= DB::table('discount_redemptions')->where('discount_id', $discount->id)->count();

            if ($used >= $discount->usage_limit) {
                throw new CheckoutException('discount_usage_limit_reached', "Mã giảm giá \"{$code}\" đã hết lượt sử dụng.");
            }
        }

        if ($discount->usage_limit_per_customer !== null) {
            if (! $this->contactIsUsable($contact)) {
                throw new CheckoutException('discount_contact_required', 'Vui lòng nhập email và số điện thoại hợp lệ để sử dụng mã giảm giá này.');
            }

            $email = mb_strtolower(trim((string) $contact['customer_email']));
            $phones = $this->phoneVariants((string) $contact['customer_phone']);
            // Existing order contacts, not an unverified account association.
            // OR counts a matching redemption just once even if both fields
            // match; authenticated account ownership additionally remains stable.
            $phoneExpression = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(orders.customer_phone), ' ', ''), '+', ''), '-', ''), '.', ''), '(', ''), ')', '')";
            $usedByCustomer = DB::table('discount_redemptions')
                ->join('orders', 'orders.id', '=', 'discount_redemptions.order_id')
                ->where('discount_redemptions.discount_id', $discount->id)
                ->where(function ($query) use ($email, $phones, $phoneExpression, $customer) {
                    $query->whereRaw('LOWER(TRIM(orders.customer_email)) = ?', [$email])
                        ->orWhereRaw($phoneExpression.' IN ('.implode(',', array_fill(0, count($phones), '?')).')', $phones);
                    if ($customer?->customer_account_id !== null) {
                        $query->orWhere('orders.customer_id', $customer->id);
                    }
                })
                ->count();

            if ($usedByCustomer >= $discount->usage_limit_per_customer) {
                throw new CheckoutException('discount_customer_limit_reached', 'Bạn đã hết lượt sử dụng mã giảm giá này.');
            }
        }

        $valueCents = Money::toCents($discount->value);

        $amountDong = $type === 'percentage'
            ? self::percentageOf($subtotalDong, $valueCents)
            : Money::centsToDong($valueCents);

        // A fixed amount can never exceed the goods total (no negative basket).
        $amountDong = max(0, min($amountDong, $subtotalDong));

        return [
            'discount_id' => $discount->id,
            'code' => $discount->code,
            'type' => $type,
            'value' => (string) $discount->value,
            'amount_dong' => $amountDong,
            'usage_limit' => $discount->usage_limit,
            'usage_limit_per_customer' => $discount->usage_limit_per_customer,
            'used_before' => $discount->usage_limit === null ? null : $used,
            'resolved_at' => $now->toIso8601String(),
        ];
    }

    private function contactIsUsable(array $contact): bool
    {
        $email = trim((string) ($contact['customer_email'] ?? ''));
        $phone = trim((string) ($contact['customer_phone'] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/^\+?[0-9 ().-]+$/D', $phone) === 1
            && preg_match('/^\d{8,15}$/D', preg_replace('/\D/', '', $phone) ?? '') === 1;
    }

    /** @return list<string> */
    private function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        $variants = [$digits];
        if (preg_match('/^0\d{9,10}$/D', $digits) === 1) {
            $variants[] = '84'.substr($digits, 1);
        } elseif (preg_match('/^84\d{9,10}$/D', $digits) === 1) {
            $variants[] = '0'.substr($digits, 2);
        }

        return $variants;
    }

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
