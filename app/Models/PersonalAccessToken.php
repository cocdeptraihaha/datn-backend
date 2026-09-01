<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    public function getConnectionName()
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }
}
