<?php

namespace App\Services\Platform;

class HealthCheckDns
{
    /**
     * Return A records only: callers must validate every result and pin the HTTPS connection.
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $addresses = @gethostbynamel($host);

        return is_array($addresses) ? $addresses : [];
    }
}
