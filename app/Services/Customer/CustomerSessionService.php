<?php

namespace App\Services\Customer;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Services\Auth\AccessTokenService;
use Carbon\CarbonInterface;

class CustomerSessionService
{
    public function __construct(private readonly AccessTokenService $tokens) {}

    public function tenantCustomerFor(CustomerAccount $account): Customer
    {
        return Customer::firstOrCreate(
            ['customer_account_id' => $account->id],
            [
                'name' => $account->name,
                'email' => $account->email,
                'phone' => $account->phone,
            ],
        );
    }

    /**
     * @return array{token: string, expires_at: CarbonInterface}
     */
    public function issueSession(CustomerAccount $account): array
    {
        $tenantId = (string) tenant('id');

        return $this->tokens->issue($account, 'customer-session:'.$tenantId, [
            'customer',
            'tenant:'.$tenantId,
        ]);
    }

    public function issueToken(CustomerAccount $account): string
    {
        return $this->issueSession($account)['token'];
    }
}
