<?php

namespace App\Support;

use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\Tenant;

/**
 * Resolve only a contact that can sign in and access this order.
 * Never use a guest customer profile email: it may be reused by phone.
 */
final class CancellationRefundContact
{
    /** @return array{email:string,url:string}|null */
    public static function forOrder(Order $order): ?array
    {
        $tenant = tenant();
        if (! $tenant instanceof Tenant) {
            return null;
        }
        $storeUrl = TenantStoreUrl::forTenant($tenant);
        if ($storeUrl === '') {
            return null;
        }

        $accountId = $order->customer?->customer_account_id;
        $email = $accountId === null
            ? $order->customer_email
            : CustomerAccount::query()->find($accountId)?->email;

        if (! is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return [
            'email' => trim($email),
            'url' => $storeUrl.'/account?'.http_build_query(['order' => $order->order_number], '', '&', PHP_QUERY_RFC3986),
        ];
    }
}
