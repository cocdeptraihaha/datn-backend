<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Http\Request;

final class CustomerRequest
{
    public static function customer(Request $request): Customer
    {
        // customer.auth sets the resolver to the tenant Customer, after verifying the central account and token.
        $customer = ($request->getUserResolver())();

        abort_unless($customer instanceof Customer, 403, 'Tài khoản không phải khách hàng.');

        return $customer;
    }
}
