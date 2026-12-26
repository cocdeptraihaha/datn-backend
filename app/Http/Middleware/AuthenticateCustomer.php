<?php

namespace App\Http\Middleware;

use App\Http\PersistedAccessToken;
use App\Models\Customer;
use App\Models\CustomerAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a central CustomerAccount token into the tenant-scoped Customer.
 * Tokens must carry both the customer actor and the current tenant id.
 */
class AuthenticateCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = ($request->getUserResolver())(null);

        abort_unless($account instanceof CustomerAccount, 403, 'Tài khoản không phải khách hàng.');

        $token = PersistedAccessToken::from($account->currentAccessToken());
        $abilities = $token->abilities ?? [];
        $tenantId = (string) tenant('id');

        abort_if(
            ! in_array('customer', $abilities, true) || ! in_array('tenant:'.$tenantId, $abilities, true),
            403,
            'Phiên đăng nhập không hợp lệ cho cửa hàng này.',
        );

        $customer = Customer::firstOrCreate(
            ['customer_account_id' => $account->id],
            [
                'name' => $account->name,
                'email' => $account->email,
                'phone' => $account->phone,
            ],
        );

        $request->attributes->set('customer_account', $account);
        $request->attributes->set('customer_token', $token);
        $request->setUserResolver(fn () => $customer);

        return $next($request);
    }
}
