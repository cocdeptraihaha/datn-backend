<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\Tenant;
use App\Services\Platform\TenantEntitlementService;

/**
 * The storefront's new-sale gate. Do not use it for an existing order's
 * payment status/resume, IPN, receipt, cancellation, shipping, or refund.
 */
final class SalesEntitlementService
{
    public const CODE = 'subscription_required';

    public const MESSAGE = 'Cửa hàng tạm ngừng nhận đơn mới. Vui lòng quay lại sau.';

    public const STATUS = 402;

    public function __construct(private readonly TenantEntitlementService $entitlements) {}

    public function hasActive(?Tenant $tenant = null): bool
    {
        $tenant ??= $this->entitlements->currentTenant();

        return $tenant !== null && $tenant->status === 'active' && $this->entitlements->hasActive($tenant);
    }

    public function assertActive(): void
    {
        if (! $this->hasActive()) {
            throw new CheckoutException(self::CODE, self::MESSAGE, [], self::STATUS);
        }
    }
}
