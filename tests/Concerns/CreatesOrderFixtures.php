<?php

namespace Tests\Concerns;

use App\Models\Order;

trait CreatesOrderFixtures
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeOrder(string $number, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'open',
            'payment_method' => 'cod',
            'subtotal' => '100000.00',
            'grand_total' => '100000.00',
            'shipping_address' => ['address' => '1 Trần Phú'],
        ], $overrides));
    }
}
