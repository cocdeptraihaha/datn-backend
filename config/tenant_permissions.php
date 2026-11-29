<?php

return [
    'owner' => ['*'],
    'admin' => ['*'],
    'staff' => [
        'categories.view',
        'attributes.view',
        'products.view',
        'products.create',
        'products.update',
        'reviews.view',
        'orders.view',
        'orders.update_status',
        'media.view',
        'media.upload',
        'site_pages.manage',
        'locations.view',
        'inventory.view',
        'inventory.adjust',
        'customers.view',
        'fulfillments.view',
        'fulfillments.update_status',
    ],

    /*
    |--------------------------------------------------------------------------
    | Staff permission groups
    |--------------------------------------------------------------------------
    |
    | Các nhóm quyền owner/admin chọn khi mời một staff. Mỗi nhóm chỉ chứa
    | permission nằm trong allowlist `staff` ở trên. Hợp các nhóm phải phủ
    | đúng allowlist đó — có test khoá điều kiện này.
    |
    */
    'staff_groups' => [
        'orders' => [
            'label' => 'Đơn hàng & xử lý giao hàng',
            'permissions' => [
                'orders.view',
                'orders.update_status',
                'fulfillments.view',
                'fulfillments.update_status',
            ],
        ],
        'catalog' => [
            'label' => 'Sản phẩm, danh mục & media',
            'permissions' => [
                'products.view',
                'products.create',
                'products.update',
                'categories.view',
                'attributes.view',
                'media.view',
                'media.upload',
            ],
        ],
        'inventory' => [
            'label' => 'Tồn kho & kho hàng',
            'permissions' => [
                'inventory.view',
                'inventory.adjust',
                'locations.view',
            ],
        ],
        'crm' => [
            'label' => 'Khách hàng & đánh giá (chỉ xem)',
            'permissions' => [
                'customers.view',
                'reviews.view',
            ],
        ],
        'design' => [
            'label' => 'Thiết kế cửa hàng',
            'permissions' => [
                'site_pages.manage',
            ],
        ],
    ],
];
