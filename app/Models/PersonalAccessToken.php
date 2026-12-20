<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    public const USER_TTL_HOURS = 8;

    public const CUSTOMER_ACCOUNT_TTL_HOURS = 24;

    public function getConnectionName()
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    public static function ttlHoursFor(?string $tokenableType): ?int
    {
        return match ($tokenableType) {
            User::class => self::USER_TTL_HOURS,
            CustomerAccount::class => self::CUSTOMER_ACCOUNT_TTL_HOURS,
            default => null,
        };
    }

    public function effectiveExpiresAt(): ?CarbonInterface
    {
        $ttlHours = self::ttlHoursFor($this->tokenable_type);

        if ($ttlHours === null) {
            return $this->expires_at;
        }

        $absoluteExpiry = $this->created_at?->copy()->addHours($ttlHours);
        $storedExpiry = $this->expires_at;

        if ($storedExpiry === null) {
            return $absoluteExpiry;
        }

        if ($absoluteExpiry === null) {
            return $storedExpiry;
        }

        return $storedExpiry->lessThan($absoluteExpiry) ? $storedExpiry : $absoluteExpiry;
    }

    public function isExpired(?CarbonInterface $at = null): bool
    {
        $at ??= now();
        $ttlHours = self::ttlHoursFor($this->tokenable_type);

        if ($ttlHours === null) {
            return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at);
        }

        if ($this->created_at === null && $this->expires_at === null) {
            return true;
        }

        return $this->effectiveExpiresAt()?->lessThanOrEqualTo($at) ?? true;
    }
}
