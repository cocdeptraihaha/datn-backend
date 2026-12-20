<?php

namespace App\Services\Auth;

use App\Models\CustomerAccount;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Carbon\CarbonInterface;

class AccessTokenService
{
    /**
     * @param  array<int, string>  $abilities
     * @return array{token: string, expires_at: CarbonInterface}
     */
    public function issue(User|CustomerAccount $tokenable, string $name, array $abilities = ['*']): array
    {
        $ttlHours = $tokenable instanceof CustomerAccount
            ? PersonalAccessToken::CUSTOMER_ACCOUNT_TTL_HOURS
            : PersonalAccessToken::USER_TTL_HOURS;

        $token = $tokenable->createToken($name, $abilities, now()->addHours($ttlHours));

        return [
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
        ];
    }

    public function expiresAt(?object $token): ?CarbonInterface
    {
        if (! $token instanceof PersonalAccessToken || ! $token->exists) {
            return null;
        }

        return $token->effectiveExpiresAt();
    }

    /**
     * @return array{expires_at: string|null}
     */
    public function expiresAtMeta(?object $token): array
    {
        return ['expires_at' => $this->expiresAt($token)?->toIso8601String()];
    }
}
