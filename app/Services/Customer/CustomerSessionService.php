<?php

namespace App\Services\Customer;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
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

    public function attachGuestOrders(Customer $customer, string $verifiedEmail): int
    {
        $email = mb_strtolower(trim($verifiedEmail));

        if ($email === '') {
            return 0;
        }

        $guestCustomerIds = Customer::query()
            ->select('id')
            ->whereNull('customer_account_id');

        return Order::query()
            ->whereNotNull('customer_email')
            ->whereRaw('LOWER(TRIM(customer_email)) = ?', [$email])
            ->where(function ($query) use ($guestCustomerIds): void {
                $query->whereNull('customer_id')
                    ->orWhereIn('customer_id', $guestCustomerIds);
            })
            ->update(['customer_id' => $customer->id]);
    }

    public function issueToken(CustomerAccount $account): string
    {
        return $this->issueSession($account)['token'];
    }
}
