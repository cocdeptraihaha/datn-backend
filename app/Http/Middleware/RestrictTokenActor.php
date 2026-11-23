<?php

namespace App\Http\Middleware;

use App\Models\CustomerAccount;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps customer tokens and merchant/superadmin tokens on separate APIs.
 */
class RestrictTokenActor
{
    public function handle(Request $request, Closure $next, string $actor): Response
    {
        $user = $request->user();

        $allowed = match ($actor) {
            'merchant' => $user instanceof User,
            'customer' => $user instanceof CustomerAccount,
            default => false,
        };

        abort_unless($allowed, 403, 'Loại tài khoản không được phép truy cập tài nguyên này.');

        return $next($request);
    }
}
