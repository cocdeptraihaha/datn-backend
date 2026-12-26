<?php

namespace App\Http;

use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

final class PersistedAccessToken
{
    /** A stateful Sanctum session can have a TransientToken instead of a revocable database token. */
    public static function from(?HasAbilities $token): ?PersonalAccessToken
    {
        return $token instanceof PersonalAccessToken ? $token : null;
    }
}
