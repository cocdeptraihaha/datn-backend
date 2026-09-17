<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Tenant\TenantAdminController;
use App\Http\Controllers\Api\Tenant\TenantInfoController;
use App\Http\Controllers\Api\Tenant\TenantMediaController;
use App\Http\Controllers\Api\Tenant\TenantProductController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'api',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->prefix('api')->group(function () {
    Route::get('/tenant-info', [TenantInfoController::class, 'show']);
    Route::get('/products', [TenantProductController::class, 'index']);

    // Admin / Management endpoints protected by Tenant RBAC
    Route::middleware(['auth:sanctum', 'tenant.role:owner,admin'])->prefix('admin')->group(function () {
        Route::get('/dashboard', [TenantAdminController::class, 'dashboard']);
        Route::get('/media', [TenantMediaController::class, 'index']);
        Route::post('/media', [TenantMediaController::class, 'store']);
        Route::post('/products/{id}/images', [TenantMediaController::class, 'assignToProduct']);
    });
});
