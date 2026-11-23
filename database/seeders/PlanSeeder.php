<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        Plan::updateOrCreate(
            ['slug' => 'starter'],
            [
                'name' => 'Starter',
                'price' => 250000.00,
                'interval' => 'month',
                'limits' => [
                    'max_products' => null,
                    'max_storage_mb' => 2048,
                ],
                'features' => [
                    'Không giới hạn sản phẩm',
                    'Tên miền phụ riêng của cửa hàng',
                    'Quản lý đơn hàng, khách hàng và tồn kho',
                    'Hỗ trợ kỹ thuật qua email',
                ],
                'is_active' => true,
            ],
        );
    }
}
