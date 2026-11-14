<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlanController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminTenantController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminUserController;
use App\Http\Controllers\Api\AppInstallController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api')->group(function () {

// Central / Platform API routes
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/stores', [AuthController::class, 'createStore']);
    });
});

// Super Admin APIs
Route::middleware(['auth:sanctum', 'superadmin'])->prefix('superadmin')->group(function () {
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
