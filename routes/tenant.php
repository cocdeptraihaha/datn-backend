<?php

declare(strict_types=1);

use App\Models\Product;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'api',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->prefix('api')->group(function () {
    Route::get('/tenant-info', function () {
        return response()->json([
            'tenant_id' => tenant('id'),
            'domain' => request()->getHost(),
            'schema' => tenant('tenancy_db_name'),
            'status' => 'active',
        ]);
    });

    Route::get('/products', function () {
        return response()->json([
            'tenant' => tenant('id'),
            'products' => Product::with(['category', 'variants.attributeValues.attribute'])->get(),
        ]);
    });

    // Admin / Management endpoints protected by Tenant RBAC
    Route::middleware(['auth:sanctum', 'tenant.role:owner,admin'])->prefix('admin')->group(function () {
        Route::get('/dashboard', function () {
            return response()->json([
                'message' => 'Welcome to store admin panel',
                'tenant' => tenant('id'),
                'user' => request()->user(),
            ]);
        });
    });
});
