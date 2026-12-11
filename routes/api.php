<?php

use App\Http\Controllers\Api\AppInstallController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankHubIpnController;
use App\Http\Controllers\Api\MerchantStoreController;
use App\Http\Controllers\Api\StaffInvitationAcceptanceController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlanController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlatformInvoiceController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminSubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminTenantController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminUserController;
use App\Http\Middleware\InitializeTenancyForAdmin;
use Illuminate\Support\Facades\Route;

// The default `api` middleware group already applies throttle:api.

Route::post('/webhooks/sepay-bank-hub', BankHubIpnController::class);

// Central / Platform API routes
Route::prefix('auth')->group(function () {
    Route::middleware('host.scope:auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/password/forgot', [AuthController::class, 'forgotPassword']);
        Route::post('/password/reset', [AuthController::class, 'resetPassword']);

        // Chấp nhận lời mời nhân viên bằng POST; mở link không tạo membership.
        Route::post('/staff-invitations/accept', StaffInvitationAcceptanceController::class);
    });

    Route::middleware('host.scope:admin')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
    });

    Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:auth'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
    });

    // Idempotent logout: succeeds even when the token is missing or already revoked.
    Route::middleware('host.scope:auth')->post('/logout', [AuthController::class, 'logout']);

    Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:admin'])->group(function () {
        Route::get('/stores', [MerchantStoreController::class, 'index']);
        Route::post('/stores', [AuthController::class, 'createStore']);
        Route::patch('/stores/{storeId}', [MerchantStoreController::class, 'update']);
        Route::delete('/stores/{storeId}', [MerchantStoreController::class, 'destroy']);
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
    Route::get('/subscriptions', [SuperAdminSubscriptionController::class, 'index']);
    Route::get('/invoices', [SuperAdminPlatformInvoiceController::class, 'index']);

    // SaaS Plans
    Route::apiResource('plans', SuperAdminPlanController::class);

    // Platform Users
    Route::get('/users', [SuperAdminUserController::class, 'index']);
    Route::put('/users/{user}/super-admin', [SuperAdminUserController::class, 'toggleSuperAdmin']);
});

// App installation API
Route::post('/apps/install', [AppInstallController::class, 'install']);
