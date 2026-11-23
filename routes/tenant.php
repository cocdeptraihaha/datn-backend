<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Tenant\CustomerAccountController;
use App\Http\Controllers\Api\Tenant\CustomerAuthController;
use App\Http\Controllers\Api\Tenant\SitePageController;
use App\Http\Controllers\Api\Tenant\TenantCartController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Controllers\Api\Tenant\TenantCheckoutController;
use App\Http\Controllers\Api\Tenant\TenantInfoController;
use App\Http\Controllers\Api\Tenant\TenantProductController;
use App\Http\Controllers\Api\Tenant\TenantReviewController;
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

    // Customer Authentication APIs (central identity, tenant-scoped session)
    Route::prefix('customer')->group(function () {
        Route::post('/register', [CustomerAuthController::class, 'register']);
        Route::post('/login', [CustomerAuthController::class, 'login']);
        Route::post('/password/forgot', [CustomerAuthController::class, 'forgotPassword']);
        Route::post('/password/reset', [CustomerAuthController::class, 'resetPassword']);
        Route::post('/sso/exchange', [CustomerAuthController::class, 'ssoExchange']);
    });

    // Customer Account Portal APIs
    Route::middleware(['auth:sanctum', 'token.actor:customer', 'customer.auth'])
        ->prefix('customer')
        ->group(function () {
            Route::get('/me', [CustomerAuthController::class, 'me']);
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            Route::post('/logout-all', [CustomerAuthController::class, 'logoutAll']);

            Route::get('/orders', [CustomerAccountController::class, 'orders']);
            Route::get('/orders/{orderNumber}', [CustomerAccountController::class, 'showOrder']);

            Route::get('/addresses', [CustomerAccountController::class, 'addresses']);
            Route::put('/addresses', [CustomerAccountController::class, 'updateAddresses']);

            Route::put('/profile', [CustomerAccountController::class, 'updateProfile']);
            Route::put('/password', [CustomerAccountController::class, 'updatePassword']);

            Route::post('/products/{identifier}/reviews', [TenantReviewController::class, 'store']);
        });
});
