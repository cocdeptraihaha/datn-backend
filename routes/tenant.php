<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Tenant\BankHubCheckoutController;
use App\Http\Controllers\Api\Tenant\CustomerAccountController;
use App\Http\Controllers\Api\Tenant\CustomerAuthController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\PaymentNoticeController;
use App\Http\Controllers\Api\Tenant\PaymentResumeController;
use App\Http\Controllers\Api\Tenant\SitePageController;
use App\Http\Controllers\Api\Tenant\TenantCartController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Controllers\Api\Tenant\TenantCheckoutController;
use App\Http\Controllers\Api\Tenant\TenantInfoController;
use App\Http\Controllers\Api\Tenant\TenantProductController;
use App\Http\Controllers\Api\Tenant\TenantReviewController;
use App\Http\Middleware\UseRequestedTenantHost;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

// The `api` group already applies throttle:api; Stancl middlewares stay last.
// UseRequestedTenantHost runs before resolution so the browser can pass the
// storefront hostname while the API base URL stays env-driven.
Route::middleware([
    'api',
    UseRequestedTenantHost::class,
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    'platform.maintenance:storefront',
])->prefix('api')->group(function () {
    // Public Storefront APIs
    Route::get('/tenant-info', [TenantInfoController::class, 'show']);
    Route::get('/shop-info', [TenantInfoController::class, 'show']);
    Route::get('/storefront-status', [TenantInfoController::class, 'status']);
    Route::get('/site-pages/{slug}', [SitePageController::class, 'show']);
    Route::get('/product-layout/{identifier}', [SitePageController::class, 'productLayout']);
    Route::get('/storefront-theme', [SitePageController::class, 'theme']);
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/products', [TenantProductController::class, 'index']);
    Route::get('/products/{identifier}', [TenantProductController::class, 'show']);
    Route::get('/products/{identifier}/reviews', [TenantReviewController::class, 'index']);

    // Cart APIs
    Route::prefix('cart')->group(function () {
        Route::get('/', [TenantCartController::class, 'show']);
        Route::middleware('tenant.open')->group(function () {
            Route::post('/items', [TenantCartController::class, 'addItem']);
            Route::put('/items/{itemId}', [TenantCartController::class, 'updateItem']);
            Route::delete('/items/{itemId}', [TenantCartController::class, 'removeItem']);
        });
    });

    // Checkout & Order APIs
    // Checkout carries its own durable submission identity (checkout_submissions),
    // so it is deliberately NOT wrapped by the HTTP response-cache middleware:
    // that cache is keyed separately and would replay a success over a different
    // payload. Placement keeps the strict throttle.
    Route::post('/checkout/quote', [TenantCheckoutController::class, 'quote'])->middleware(['throttle:checkout-quote', 'tenant.open']);
    Route::post('/checkout', [TenantCheckoutController::class, 'placeOrder'])->middleware(['throttle:checkout', 'tenant.open']);
    Route::get('/orders/{orderNumber}', [TenantCheckoutController::class, 'showOrder']);
    Route::get('/checkout/sepay-bank-hub', [BankHubCheckoutController::class, 'availability']);
    Route::get('/checkout/sepay-bank-hub/status', [BankHubCheckoutController::class, 'status']);
    Route::post('/checkout/sepay-bank-hub/simulate', [BankHubCheckoutController::class, 'simulate'])
        ->middleware('throttle:bank-hub-simulate');
    Route::post('/checkout/vnpay-callback', [TenantCheckoutController::class, 'handleVNPayCallback']);
    Route::get('/checkout/vnpay-callback', [TenantCheckoutController::class, 'handleVNPayCallback']);

    // Customer Authentication APIs (central identity, passwordless email OTP)
    Route::prefix('customer')->group(function () {
        Route::post('/otp/request', [CustomerAuthController::class, 'requestOtp'])
            ->middleware('throttle:customer-otp-send');
        Route::post('/otp/verify', [CustomerAuthController::class, 'verifyOtp'])
            ->middleware('throttle:customer-otp-verify');
    });

    // Customer Account Portal APIs
    // customer.auth already enforces the CustomerAccount actor and token abilities.
    Route::middleware(['auth:sanctum', 'customer.auth'])
        ->prefix('customer')
        ->group(function () {
            Route::get('/me', [CustomerAuthController::class, 'me']);
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            Route::post('/logout-all', [CustomerAuthController::class, 'logoutAll']);

            Route::get('/orders', [CustomerAccountController::class, 'orders']);
            Route::get('/orders/{orderNumber}', [CustomerAccountController::class, 'showOrder']);

            // Payment recovery and evidence stay scoped to the signed-in
            // customer; the id is resolved against that customer's orders.
            Route::post('/orders/{id}/payment/resume', [PaymentResumeController::class, 'store']);
            Route::get('/orders/{id}/receipt', [InvoiceController::class, 'receipt']);
            Route::get('/payment-notices', [PaymentNoticeController::class, 'customer']);

            Route::get('/addresses', [CustomerAccountController::class, 'addresses']);
            Route::put('/addresses', [CustomerAccountController::class, 'updateAddresses']);

            Route::put('/profile', [CustomerAccountController::class, 'updateProfile']);

            Route::post('/products/{identifier}/reviews', [TenantReviewController::class, 'store']);
        });
});
