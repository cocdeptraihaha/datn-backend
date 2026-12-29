<?php

namespace App\Support;

use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\Tenant;

/**
 * A linked buyer's verified login email takes precedence over a checkout
 * contact. Never source guest contact from a profile found by telephone.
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

        return ['email' => trim($email), 'url' => $storeUrl];
    }

    /** A legacy alias is not proof of control of an external domain. */
    public static function supportsRecipientLink(string $storeUrl): bool
    {
        $domain = parse_url($storeUrl, PHP_URL_HOST);

        return is_string($domain) && TenantDomains::isCurrentRootSubdomain($domain)
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && ($storeUrl === TenantStoreUrl::forDomain($domain))
            && (str_starts_with($storeUrl, 'https://') || str_ends_with($domain, '.localhost'));
    }
}
