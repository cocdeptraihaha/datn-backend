<?php

namespace Tests\Concerns;

use App\Models\Product;

trait CreatesProductFixtures
{
    protected function makeProduct(string $name, float $price = 100000, bool $active = true): Product
    {
        return Product::create([
            'name' => $name,
            'slug' => 'sp-'.uniqid(),
            'base_price' => $price,
            'is_active' => $active,
        ]);
    }
}
