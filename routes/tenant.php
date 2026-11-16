<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Tenant\AdminAccessController;
use App\Http\Controllers\Api\Tenant\CustomerAccountController;
use App\Http\Controllers\Api\Tenant\CustomerAuthController;
use App\Http\Controllers\Api\Tenant\CustomerController;
use App\Http\Controllers\Api\Tenant\DashboardController;
use App\Http\Controllers\Api\Tenant\DiscountController;
use App\Http\Controllers\Api\Tenant\FulfillmentController;
use App\Http\Controllers\Api\Tenant\InventoryController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\LocationController;
use App\Http\Controllers\Api\Tenant\NotificationController;
use App\Http\Controllers\Api\Tenant\ReturnController;
use App\Http\Controllers\Api\Tenant\SitePageAdminController;
use App\Http\Controllers\Api\Tenant\SitePageController;
use App\Http\Controllers\Api\Tenant\TenantAdminOrderController;
use App\Http\Controllers\Api\Tenant\TenantAdminProductController;
use App\Http\Controllers\Api\Tenant\TenantAdminReviewController;
use App\Http\Controllers\Api\Tenant\TenantAttributeController;
use App\Http\Controllers\Api\Tenant\TenantCartController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Controllers\Api\Tenant\TenantCheckoutController;
use App\Http\Controllers\Api\Tenant\TenantInfoController;
use App\Http\Controllers\Api\Tenant\TenantMediaController;
use App\Http\Controllers\Api\Tenant\TenantProductController;
use App\Http\Controllers\Api\Tenant\TenantReviewController;
use App\Http\Controllers\Api\Tenant\TenantStaffController;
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
    Route::get('/site-pages/{slug}', [SitePageController::class, 'show']);
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/products', [TenantProductController::class, 'index']);
    Route::get('/products/{identifier}', [TenantProductController::class, 'show']);
    Route::get('/products/{identifier}/reviews', [TenantReviewController::class, 'index']);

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
        Route::post('/register', [CustomerAuthController::class, 'register']);
        Route::post('/login', [CustomerAuthController::class, 'login']);
    });

    // Customer Account Portal APIs
    Route::middleware('auth:sanctum')->prefix('customer')->group(function () {
        Route::get('/me', [CustomerAuthController::class, 'me']);
        Route::post('/logout', [CustomerAuthController::class, 'logout']);

        Route::get('/orders', [CustomerAccountController::class, 'orders']);
        Route::get('/orders/{orderNumber}', [CustomerAccountController::class, 'showOrder']);

        Route::get('/addresses', [CustomerAccountController::class, 'addresses']);
        Route::put('/addresses', [CustomerAccountController::class, 'updateAddresses']);

        Route::put('/profile', [CustomerAccountController::class, 'updateProfile']);
        Route::put('/password', [CustomerAccountController::class, 'updatePassword']);

        Route::post('/products/{identifier}/reviews', [TenantReviewController::class, 'store']);
    });

    // Admin / Management endpoints protected by Tenant RBAC
    Route::middleware(['auth:sanctum', 'tenant.role:owner,admin,staff'])->prefix('admin')->group(function () {
        Route::get('/access-context', [AdminAccessController::class, 'show']);

        Route::middleware('tenant.permission:site_pages.manage')->prefix('site-pages')->group(function () {
            Route::get('/', [SitePageAdminController::class, 'index']);
            Route::get('/{slug}', [SitePageAdminController::class, 'show']);
            Route::put('/{slug}/draft', [SitePageAdminController::class, 'updateDraft']);
            Route::post('/{slug}/publish', [SitePageAdminController::class, 'publish']);
        });

        Route::middleware('tenant.permission:staff.manage')->group(function () {
            Route::get('/staff', [TenantStaffController::class, 'index']);
            Route::post('/staff', [TenantStaffController::class, 'store']);
            Route::delete('/staff/{staff}', [TenantStaffController::class, 'destroy']);
        });

        Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('tenant.permission:dashboard.view');

        Route::middleware('tenant.permission:categories.view')->group(function () {
            Route::get('/categories', [TenantCategoryController::class, 'index']);
            Route::get('/categories/{category}', [TenantCategoryController::class, 'show']);
        });
        Route::middleware('tenant.permission:categories.manage')->group(function () {
            Route::post('/categories', [TenantCategoryController::class, 'store']);
            Route::put('/categories/{category}', [TenantCategoryController::class, 'update']);
            Route::patch('/categories/{category}', [TenantCategoryController::class, 'update']);
            Route::delete('/categories/{category}', [TenantCategoryController::class, 'destroy']);
        });

        Route::middleware('tenant.permission:attributes.view')->group(function () {
            Route::get('/attributes', [TenantAttributeController::class, 'index']);
            Route::get('/attributes/{attribute}', [TenantAttributeController::class, 'show']);
        });
        Route::middleware('tenant.permission:attributes.manage')->group(function () {
            Route::post('/attributes', [TenantAttributeController::class, 'store']);
            Route::put('/attributes/{attribute}', [TenantAttributeController::class, 'update']);
            Route::patch('/attributes/{attribute}', [TenantAttributeController::class, 'update']);
            Route::delete('/attributes/{attribute}', [TenantAttributeController::class, 'destroy']);
            Route::post('/attributes/{id}/values', [TenantAttributeController::class, 'storeValue']);
            Route::delete('/attributes/values/{valueId}', [TenantAttributeController::class, 'destroyValue']);
        });

        Route::middleware('tenant.permission:products.view')->group(function () {
            Route::get('/products', [TenantAdminProductController::class, 'index']);
            Route::get('/products/{product}', [TenantAdminProductController::class, 'show']);
        });
        Route::middleware('tenant.permission:products.create')->post('/products', [TenantAdminProductController::class, 'store']);
        Route::middleware('tenant.permission:products.update')->group(function () {
            Route::put('/products/{product}', [TenantAdminProductController::class, 'update']);
            Route::patch('/products/{product}', [TenantAdminProductController::class, 'update']);
            Route::post('/products/{id}/variants', [TenantAdminProductController::class, 'storeVariant']);
            Route::put('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'updateVariant']);
            Route::post('/products/{id}/images', [TenantMediaController::class, 'assignToProduct']);
        });
        Route::middleware('tenant.permission:products.delete')->group(function () {
            Route::delete('/products/{product}', [TenantAdminProductController::class, 'destroy']);
            Route::delete('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'destroyVariant']);
        });

        Route::get('/reviews', [TenantAdminReviewController::class, 'index'])->middleware('tenant.permission:reviews.view');
        Route::put('/reviews/{id}/status', [TenantAdminReviewController::class, 'updateStatus'])->middleware('tenant.permission:reviews.moderate');

        Route::middleware('tenant.permission:orders.view')->group(function () {
            Route::get('/orders', [TenantAdminOrderController::class, 'index']);
            Route::get('/orders/{id}', [TenantAdminOrderController::class, 'show']);
        });
        Route::put('/orders/{id}/status', [TenantAdminOrderController::class, 'updateStatus'])->middleware('tenant.permission:orders.update_status');

        Route::get('/media', [TenantMediaController::class, 'index'])->middleware('tenant.permission:media.view');
        Route::post('/media', [TenantMediaController::class, 'store'])->middleware('tenant.permission:media.upload');

        Route::middleware('tenant.permission:locations.view')->group(function () {
            Route::get('/locations', [LocationController::class, 'index']);
            Route::get('/locations/{location}', [LocationController::class, 'show']);
        });
        Route::middleware('tenant.permission:locations.manage')->group(function () {
            Route::post('/locations', [LocationController::class, 'store']);
            Route::put('/locations/{location}', [LocationController::class, 'update']);
            Route::patch('/locations/{location}', [LocationController::class, 'update']);
            Route::delete('/locations/{location}', [LocationController::class, 'destroy']);
        });

        Route::middleware('tenant.permission:inventory.view')->group(function () {
            Route::get('/inventory/levels', [InventoryController::class, 'levels']);
        });
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->middleware('tenant.permission:inventory.adjust');

        Route::apiResource('discounts', DiscountController::class)->middleware('tenant.permission:discounts.manage');

        Route::middleware('tenant.permission:customers.view')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        });
        Route::post('/customers/{customer}/loyalty-points', [CustomerController::class, 'updateLoyaltyPoints'])->middleware('tenant.permission:customers.manage');

        Route::middleware('tenant.permission:fulfillments.view')->group(function () {
            Route::get('/fulfillments', [FulfillmentController::class, 'index']);
            Route::get('/fulfillments/{id}', [FulfillmentController::class, 'show']);
        });
        Route::put('/fulfillments/{id}/status', [FulfillmentController::class, 'updateStatus'])->middleware('tenant.permission:fulfillments.update_status');

        Route::apiResource('invoices', InvoiceController::class)->only(['index', 'show', 'store'])->middleware('tenant.permission:invoices.view');
        Route::apiResource('notifications', NotificationController::class)->only(['index', 'show'])->middleware('tenant.permission:notifications.view');

        Route::get('/returns', [ReturnController::class, 'index'])->middleware('tenant.permission:returns.view');
        Route::post('/orders/{orderId}/returns', [ReturnController::class, 'processReturn'])->middleware('tenant.permission:returns.process');
        Route::post('/returns/{returnId}/restock', [ReturnController::class, 'restockReturn'])->middleware('tenant.permission:returns.restock');
    });
});
