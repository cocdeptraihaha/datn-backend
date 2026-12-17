<?php

use App\Http\Middleware\AuthenticateCustomer;
use App\Http\Middleware\CheckTenantPermission;
use App\Http\Middleware\CheckTenantRole;
use App\Http\Middleware\EnforceSupportAccess;
use App\Http\Middleware\EnforceTenantNotSuspended;
use App\Http\Middleware\EnsureHostScope;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\EnsureMaintenanceMode;
use App\Http\Middleware\EnsurePlatformPermission;
use App\Http\Middleware\EnsureTenantOpenForSales;
use App\Http\Middleware\IdempotencyMiddleware;
use App\Http\Middleware\InitializeTenancyForAdmin;
use App\Http\Middleware\RecordApiMetrics;
use App\Http\Middleware\RestrictTokenActor;
use App\Http\Middleware\ServerTiming;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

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
            'tenant.writable' => EnforceTenantNotSuspended::class,
            'tenant.open' => EnsureTenantOpenForSales::class,
            'superadmin' => EnsureIsSuperAdmin::class,
            'platform.permission' => EnsurePlatformPermission::class,
            'platform.maintenance' => EnsureMaintenanceMode::class,
            'support.access.guard' => EnforceSupportAccess::class,
            'idempotency' => IdempotencyMiddleware::class,
            'host.scope' => EnsureHostScope::class,
            'customer.auth' => AuthenticateCustomer::class,
            'token.actor' => RestrictTokenActor::class,
        ]);

        // Route model binding must resolve tenant models after the tenant
        // schema is selected, otherwise `{media}`, `{product}`, ... query the
        // central connection and hit "relation does not exist".
        $middleware->prependToPriorityList(SubstituteBindings::class, InitializeTenancyForAdmin::class);

        // Local-only profiling header (see ServerTiming middleware).
        $middleware->api(prepend: [ServerTiming::class]);
        $middleware->api(append: [RecordApiMetrics::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
