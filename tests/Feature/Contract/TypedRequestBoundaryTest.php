<?php

namespace Tests\Feature\Contract;

use App\Http\Middleware\InitializeTenancyForAdmin;
use App\Http\PersistedAccessToken;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Support\CustomerRequest;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TypedRequestBoundaryTest extends TestCase
{
    public function test_customer_helper_uses_the_tenant_customer_resolver(): void
    {
        $request = Request::create('/');
        $customer = new Customer;
        $request->setUserResolver(fn () => $customer);

        $this->assertSame($customer, CustomerRequest::customer($request));
    }

    public function test_customer_helper_rejects_the_wrong_actor(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => new User);

        try {
            CustomerRequest::customer($request);
            $this->fail('The central merchant user must not be treated as a tenant customer.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_merchant_tenancy_rejects_a_customer_account_before_resolving_membership(): void
    {
        $request = Request::create('/api/admin/products');
        $request->setUserResolver(fn () => new CustomerAccount);

        $response = (new InitializeTenancyForAdmin)->handle($request, function () {
            $this->fail('The request must not enter a merchant tenant.');
        });

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_token_helper_only_accepts_persisted_tokens(): void
    {
        $token = new PersonalAccessToken;
        $this->assertSame($token, PersistedAccessToken::from($token));
        $this->assertNull(PersistedAccessToken::from(new TransientToken));
        $this->assertNull(PersistedAccessToken::from(null));
    }
}
