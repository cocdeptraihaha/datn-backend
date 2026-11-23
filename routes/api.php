<?php

use App\Http\Controllers\Api\AppInstallController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CustomerSsoController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlanController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminTenantController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminUserController;
use App\Http\Middleware\InitializeTenancyForAdmin;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api')->group(function () {

    // Central / Platform API routes
    Route::prefix('auth')->group(function () {
        Route::middleware('host.scope:auth')->group(function () {
            Route::post('/login', [AuthController::class, 'login']);
            Route::post('/password/forgot', [AuthController::class, 'forgotPassword']);
            Route::post('/password/reset', [AuthController::class, 'resetPassword']);
        });

        Route::middleware('host.scope:admin')->group(function () {
            Route::post('/register', [AuthController::class, 'register']);
        });

        Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:auth'])->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });

        Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:admin'])->group(function () {
            Route::post('/stores', [AuthController::class, 'createStore']);
        });
    });

    // Merchant subscription: account-level plan required before creating a store.
    Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:admin'])
        ->prefix('subscription')
        ->group(function () {
            Route::get('/', [SubscriptionController::class, 'show']);
            Route::get('/plans', [SubscriptionController::class, 'plans']);
            Route::post('/trial', [SubscriptionController::class, 'trial']);
            Route::post('/subscribe', [SubscriptionController::class, 'subscribe']);
        });

    // Customer SSO on the root host: central identity only, tenant sessions are exchanged there.
    Route::middleware('host.scope:admin')->prefix('customer/sso')->group(function () {
        Route::post('/login', [CustomerSsoController::class, 'login']);
    });
    Route::middleware(['host.scope:admin', 'auth:sanctum', 'token.actor:customer'])
        ->prefix('customer/sso')
        ->group(function () {
            Route::post('/code', [CustomerSsoController::class, 'code']);
            Route::post('/logout', [CustomerSsoController::class, 'logout']);
        });

    // Merchant admin APIs run on the root host and resolve the tenant from the user.
    Route::middleware([
        'host.scope:admin',
        'auth:sanctum',
        'token.actor:merchant',
        InitializeTenancyForAdmin::class,
        'tenant.role:owner,admin,staff',
    ])->prefix('admin')->group(base_path('routes/admin.php'));

    // Super Admin APIs
    Route::middleware(['host.scope:platform', 'auth:sanctum', 'token.actor:merchant', 'superadmin'])->prefix('superadmin')->group(function () {
        Route::get('/dashboard', [SuperAdminDashboardController::class, 'index']);

        // Tenant management
        Route::get('/tenants', [SuperAdminTenantController::class, 'index']);
        Route::get('/tenants/{id}', [SuperAdminTenantController::class, 'show']);
        Route::put('/tenants/{id}/status', [SuperAdminTenantController::class, 'updateStatus']);
        Route::post('/tenants/{id}/subscription', [SuperAdminTenantController::class, 'updateSubscription']);

        // SaaS Plans
        Route::apiResource('plans', SuperAdminPlanController::class);

        // Platform Users
        Route::get('/users', [SuperAdminUserController::class, 'index']);
        Route::put('/users/{user}/super-admin', [SuperAdminUserController::class, 'toggleSuperAdmin']);
    });

    // App installation API
    Route::post('/apps/install', [AppInstallController::class, 'install']);

});
