<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Tenant\TenantAdminController;
use App\Http\Controllers\Api\Tenant\TenantAdminOrderController;
use App\Http\Controllers\Api\Tenant\TenantAdminProductController;
use App\Http\Controllers\Api\Tenant\TenantAttributeController;
use App\Http\Controllers\Api\Tenant\TenantCartController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Controllers\Api\Tenant\TenantCheckoutController;
use App\Http\Controllers\Api\Tenant\TenantInfoController;
use App\Http\Controllers\Api\Tenant\TenantMediaController;
use App\Http\Controllers\Api\Tenant\TenantProductController;
use App\Http\Controllers\Api\Tenant\LocationController;
use App\Http\Controllers\Api\Tenant\InventoryController;
use App\Http\Controllers\Api\Tenant\FulfillmentController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'api',
    'throttle:api',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->prefix('api')->group(function () {
    // Public Storefront APIs
    Route::get('/tenant-info', [TenantInfoController::class, 'show']);
    Route::get('/shop-info', [TenantInfoController::class, 'show']);
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/products', [TenantProductController::class, 'index']);
    Route::get('/products/{identifier}', [TenantProductController::class, 'show']);

    // Cart APIs
    Route::prefix('cart')->group(function () {
        Route::get('/', [TenantCartController::class, 'show']);
        Route::post('/items', [TenantCartController::class, 'addItem']);
        Route::put('/items/{itemId}', [TenantCartController::class, 'updateItem']);
        Route::delete('/items/{itemId}', [TenantCartController::class, 'removeItem']);
    });

    // Checkout & Order APIs
    Route::middleware(['idempotency'])->group(function () {
        Route::post('/checkout', [TenantCheckoutController::class, 'placeOrder'])->middleware('throttle:checkout');
    });
    Route::get('/orders/{orderNumber}', [TenantCheckoutController::class, 'showOrder']);
    Route::post('/checkout/vnpay-callback', [TenantCheckoutController::class, 'handleVNPayCallback']);
    Route::get('/checkout/vnpay-callback', [TenantCheckoutController::class, 'handleVNPayCallback']);

    // Customer Authentication APIs
    Route::prefix('customer')->group(function () {
        Route::post('/register', [\App\Http\Controllers\Api\Tenant\CustomerAuthController::class, 'register']);
        Route::post('/login', [\App\Http\Controllers\Api\Tenant\CustomerAuthController::class, 'login']);
    });

    // Customer Account Portal APIs
    Route::middleware('auth:sanctum')->prefix('customer')->group(function () {
        Route::get('/me', [\App\Http\Controllers\Api\Tenant\CustomerAuthController::class, 'me']);
        Route::post('/logout', [\App\Http\Controllers\Api\Tenant\CustomerAuthController::class, 'logout']);

        Route::get('/orders', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'orders']);
        Route::get('/orders/{orderNumber}', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'showOrder']);

        Route::get('/addresses', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'addresses']);
        Route::put('/addresses', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'updateAddresses']);

        Route::put('/profile', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'updateProfile']);
        Route::put('/password', [\App\Http\Controllers\Api\Tenant\CustomerAccountController::class, 'updatePassword']);
    });

    // Admin / Management endpoints protected by Tenant RBAC
    Route::middleware(['auth:sanctum', 'tenant.role:owner,admin'])->prefix('admin')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Api\Tenant\DashboardController::class, 'index']);

        // Categories
        Route::apiResource('categories', TenantCategoryController::class);

        // Attributes & Values
        Route::apiResource('attributes', TenantAttributeController::class);
        Route::post('/attributes/{id}/values', [TenantAttributeController::class, 'storeValue']);
        Route::delete('/attributes/values/{valueId}', [TenantAttributeController::class, 'destroyValue']);

        // Products & Variants
        Route::apiResource('products', TenantAdminProductController::class);
        Route::post('/products/{id}/variants', [TenantAdminProductController::class, 'storeVariant']);
        Route::put('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'updateVariant']);
        Route::delete('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'destroyVariant']);

        // Orders
        Route::get('/orders', [TenantAdminOrderController::class, 'index']);
        Route::get('/orders/{id}', [TenantAdminOrderController::class, 'show']);
        Route::put('/orders/{id}/status', [TenantAdminOrderController::class, 'updateStatus']);

        // Media
        Route::get('/media', [TenantMediaController::class, 'index']);
        Route::post('/media', [TenantMediaController::class, 'store']);
        Route::post('/products/{id}/images', [TenantMediaController::class, 'assignToProduct']);

        // Locations
        Route::apiResource('locations', LocationController::class);

        // Inventory
        Route::get('/inventory/levels', [InventoryController::class, 'levels']);
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);

        // Discounts
        Route::apiResource('discounts', \App\Http\Controllers\Api\Tenant\DiscountController::class);

        // Customers (CRM)
        Route::get('/customers', [\App\Http\Controllers\Api\Tenant\CustomerController::class, 'index']);
        Route::get('/customers/{customer}', [\App\Http\Controllers\Api\Tenant\CustomerController::class, 'show']);
        Route::post('/customers/{customer}/loyalty-points', [\App\Http\Controllers\Api\Tenant\CustomerController::class, 'updateLoyaltyPoints']);

        // Fulfillments
        Route::get('/fulfillments', [FulfillmentController::class, 'index']);
        Route::get('/fulfillments/{id}', [FulfillmentController::class, 'show']);
        Route::put('/fulfillments/{id}/status', [FulfillmentController::class, 'updateStatus']);

        // Invoices
        Route::apiResource('invoices', \App\Http\Controllers\Api\Tenant\InvoiceController::class)->only(['index', 'show', 'store']);

        // Notifications
        Route::apiResource('notifications', \App\Http\Controllers\Api\Tenant\NotificationController::class)->only(['index', 'show']);
    });
});
