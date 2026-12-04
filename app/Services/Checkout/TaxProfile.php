<?php

namespace App\Services\Checkout;

/**
 * Tax profile snapshot.
 *
 * No merchant tax profile has been approved or configured, so the quote must
 * say "unconfigured" rather than inventing a rate or labelling the order as
 * tax exempt. Enabling real tax/invoicing is gated on an approved profile.
 */
final class TaxProfile
{
    public static function snapshot(): array
    {
        return [
            'profile' => null,
            'status' => 'unconfigured',
            'determined' => false,
            'rate_basis_points' => null,
            'amount_dong' => 0,
            'note' => 'Chưa có hồ sơ thuế đã duyệt cho cửa hàng; không áp thuế.',
        ];
    }
}
