<?php

namespace App\Services\Platform\Contracts;

interface SslProbe
{
    /**
     * @return array{valid: bool, error: ?string}
     */
    public function check(string $domain): array;
}
