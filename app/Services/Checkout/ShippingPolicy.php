<?php

namespace App\Services\Checkout;

/**
 * Shipping policy snapshot.
 *
 * The current checkout has no verified shipping table, route or merchant
 * configuration. The only honest policy is therefore the existing behaviour:
 * free shipping. The snapshot is stored on the quote/order so a later policy
 * change can never rewrite an already-placed order.
 */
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
