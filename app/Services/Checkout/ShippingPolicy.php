<?php

namespace App\Services\Checkout;

final class ShippingPolicy
{
    public const CODE = 'flat_free';

    public static function snapshot(): array
    {
        return [
            'code' => self::CODE,
            'label' => 'Miễn phí vận chuyển',
            'amount_dong' => 0,
            'source' => 'existing_free_shipping_behaviour',
        ];
    }
}
