<?php

namespace App\Services\Customer;

use App\Models\Customer;
use App\Models\CustomerAccount;

class CustomerSessionService
{
    /**
     * Each tenant keeps its own customer profile row; the central account owns identity.
     * Existing unlinked customer rows are intentionally not claimed by email (account takeover risk).
     */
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

    public function issueToken(CustomerAccount $account): string
    {
        $tenantId = (string) tenant('id');

        return $account->createToken('customer-session:'.$tenantId, [
            'customer',
            'tenant:'.$tenantId,
        ])->plainTextToken;
    }
}
