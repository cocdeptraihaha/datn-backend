<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Storefront\AiStorefrontController;
use App\Http\Controllers\Api\Storefront\BankHubCheckoutController;
use App\Http\Controllers\Api\Storefront\CartController;
use App\Http\Controllers\Api\Storefront\CheckoutController;
use App\Http\Controllers\Api\Storefront\CustomerAccountController;
use App\Http\Controllers\Api\Storefront\CustomerAfterSaleController;
use App\Http\Controllers\Api\Storefront\CustomerAuthController;
use App\Http\Controllers\Api\Storefront\CustomerCancellationRefundController;
use App\Http\Controllers\Api\Storefront\CustomerOrderActionController;
use App\Http\Controllers\Api\Storefront\InfoController;
use App\Http\Controllers\Api\Storefront\PaymentResumeController;
use App\Http\Controllers\Api\Storefront\ProductController;
use App\Http\Controllers\Api\Storefront\RefundRecipientLinkController;
use App\Http\Controllers\Api\Storefront\ReviewController;
use App\Http\Controllers\Api\Storefront\SitePageController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\PaymentNoticeController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Middleware\UseRequestedTenantHost;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'api',
    UseRequestedTenantHost::class,
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    'platform.maintenance:storefront',
])->prefix('api')->group(function () {
    Route::prefix('refund-recipient-links')->middleware('throttle:refund-recipient')->group(function () {
        Route::post('/inspect', [RefundRecipientLinkController::class, 'inspect']);
        Route::post('/submit', [RefundRecipientLinkController::class, 'submit']);
    });
    Route::get('/tenant-info', [InfoController::class, 'show']);
    Route::get('/shop-info', [InfoController::class, 'show']);
    Route::get('/storefront-status', [InfoController::class, 'status']);
    Route::get('/ai/storefront/status', [AiStorefrontController::class, 'status']);
    Route::post('/ai/storefront/chat', [AiStorefrontController::class, 'chat'])->middleware('throttle:ai');
    Route::get('/site-pages/{slug}', [SitePageController::class, 'show']);
    Route::get('/product-layout/{identifier}', [SitePageController::class, 'productLayout']);
    Route::get('/storefront-theme', [SitePageController::class, 'theme']);
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{identifier}', [ProductController::class, 'show']);
    Route::get('/products/{identifier}/related', [ProductController::class, 'related']);
    Route::get('/products/{identifier}/reviews', [ReviewController::class, 'index']);

    Route::prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'show']);
        Route::middleware('tenant.open')->group(function () {
            Route::post('/items', [CartController::class, 'addItem']);
            Route::put('/items/{itemId}', [CartController::class, 'updateItem']);
            Route::delete('/items/{itemId}', [CartController::class, 'removeItem']);
        });
    });

    Route::post('/checkout/quote', [CheckoutController::class, 'quote'])->middleware(['throttle:checkout-quote', 'tenant.open']);
    Route::post('/checkout', [CheckoutController::class, 'placeOrder'])->middleware(['throttle:checkout', 'tenant.open']);
    Route::get('/orders/{orderNumber}', [CheckoutController::class, 'showOrder']);
    Route::get('/checkout/sepay-bank-hub', [BankHubCheckoutController::class, 'availability']);
    Route::get('/checkout/sepay-bank-hub/status', [BankHubCheckoutController::class, 'status']);
    Route::post('/checkout/sepay-bank-hub/simulate', [BankHubCheckoutController::class, 'simulate'])
        ->middleware('throttle:bank-hub-simulate');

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
            Route::get('/orders/{orderNumber}/actions', [CustomerOrderActionController::class, 'actions']);
            Route::post('/orders/{orderNumber}/cancel', [CustomerOrderActionController::class, 'cancel']);
            Route::post('/orders/{orderNumber}/requests', [CustomerOrderActionController::class, 'storeRequest']);
            Route::get('/orders/{orderNumber}/cancellation-refund', [CustomerCancellationRefundController::class, 'show']);
            Route::patch('/orders/{orderNumber}/cancellation-refund', [CustomerCancellationRefundController::class, 'update']);

            Route::get('/orders/{orderNumber}/after-sales/eligibility', [CustomerAfterSaleController::class, 'eligibility']);
            Route::post('/orders/{orderNumber}/after-sales', [CustomerAfterSaleController::class, 'store']);
            Route::get('/after-sales', [CustomerAfterSaleController::class, 'index']);
            Route::post('/after-sales/evidence', [CustomerAfterSaleController::class, 'uploadEvidence']);
            Route::get('/after-sales/evidence/{id}', [CustomerAfterSaleController::class, 'evidenceFile'])->whereNumber('id');
            Route::get('/after-sales/{id}', [CustomerAfterSaleController::class, 'show'])->whereNumber('id');
            Route::patch('/after-sales/{id}/bank-account', [CustomerAfterSaleController::class, 'updateBankAccount'])->whereNumber('id');
            Route::post('/after-sales/{id}/cancel', [CustomerAfterSaleController::class, 'cancel'])->whereNumber('id');
            Route::patch('/after-sales/{id}/return-shipment', [CustomerAfterSaleController::class, 'updateReturnShipment'])->whereNumber('id');
            Route::post('/after-sales/{id}/conversion/respond', [CustomerAfterSaleController::class, 'respondConversion'])->whereNumber('id');

            Route::post('/orders/{id}/payment/resume', [PaymentResumeController::class, 'store']);
            Route::get('/orders/{id}/receipt', [InvoiceController::class, 'receipt']);
            Route::get('/payment-notices', [PaymentNoticeController::class, 'customer']);

            Route::get('/addresses', [CustomerAccountController::class, 'addresses']);
            Route::put('/addresses', [CustomerAccountController::class, 'updateAddresses']);

            Route::put('/profile', [CustomerAccountController::class, 'updateProfile']);

            Route::post('/products/{identifier}/reviews', [ReviewController::class, 'store']);
        });
});
