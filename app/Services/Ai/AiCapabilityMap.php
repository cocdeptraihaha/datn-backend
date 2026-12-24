<?php

namespace App\Services\Ai;

class AiCapabilityMap
{
    /** @var array<int, string> */
    public const TOPICS = [
        'products',
        'inventory',
        'orders',
        'revenue',
        'promotions',
        'descriptions',
        'promotion_ideas',
        'layout_create',
        'layout_reorder',
        'layout_colors',
        'layout_copy',
    ];

    /** @var array<int, string> */
    public const SETTING_KEYS = [
        'storefront',
        'merchant',
        'products',
        'inventory',
        'orders',
        'revenue',
        'promotions',
        'descriptions',
        'promotion_ideas',
        'layout_create',
        'layout_reorder',
        'layout_colors',
        'layout_copy',
    ];

    /** @var array<string, string> */
    public const LAYOUT_ACTIONS = [
        'create' => 'layout_create',
        'reorder' => 'layout_reorder',
        'colors' => 'layout_colors',
        'copy' => 'layout_copy',
    ];

    /**
     * Every source a topic reads must be covered by its required permissions.
     *
     * @var array<string, array<int, string>>
     */
    private const REQUIRED_PERMISSIONS = [
        'products' => ['products.view'],
        'inventory' => ['inventory.view', 'products.view'],
        'orders' => ['orders.view'],
        'revenue' => ['orders.view', 'dashboard.view'],
        'promotions' => ['discounts.manage'],
        'descriptions' => [],
        'promotion_ideas' => ['discounts.manage'],
        'layout_create' => ['site_pages.manage'],
        'layout_reorder' => ['site_pages.manage'],
        'layout_colors' => ['site_pages.manage'],
        'layout_copy' => ['site_pages.manage'],
    ];

    /**
     * @param  array<int, string>  $permissions
     */
    public static function allows(array $permissions, string $topic): bool
    {
        if (in_array('*', $permissions, true)) {
            return true;
        }

        if ($topic === 'descriptions') {
            return in_array('products.view', $permissions, true)
                || in_array('products.create', $permissions, true)
                || in_array('products.update', $permissions, true);
        }

        $required = self::REQUIRED_PERMISSIONS[$topic] ?? null;

        if ($required === null) {
            return false;
        }

        return array_diff($required, $permissions) === [];
    }
}
