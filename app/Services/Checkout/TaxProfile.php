<?php

namespace App\Services\Checkout;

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
