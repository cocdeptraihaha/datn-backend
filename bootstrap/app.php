<?php

use App\Http\Middleware\AuthenticateCustomer;
use App\Http\Middleware\CheckTenantPermission;
use App\Http\Middleware\CheckTenantRole;
use App\Http\Middleware\EnsureHostScope;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\IdempotencyMiddleware;
use App\Http\Middleware\RestrictTokenActor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.role' => CheckTenantRole::class,
            'tenant.permission' => CheckTenantPermission::class,
            'superadmin' => EnsureIsSuperAdmin::class,
            'idempotency' => IdempotencyMiddleware::class,
            'host.scope' => EnsureHostScope::class,
            'customer.auth' => AuthenticateCustomer::class,
            'token.actor' => RestrictTokenActor::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
