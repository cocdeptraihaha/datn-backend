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
        'notifications.view',
    ],
];
