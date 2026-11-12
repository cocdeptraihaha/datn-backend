<?php

return [
    'owner' => ['*'],
    'admin' => ['*'],
    'staff' => [
        'dashboard.view',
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
        'locations.view',
        'inventory.view',
        'inventory.adjust',
        'customers.view',
        'fulfillments.view',
        'fulfillments.update_status',
        'notifications.view',
    ],
];
