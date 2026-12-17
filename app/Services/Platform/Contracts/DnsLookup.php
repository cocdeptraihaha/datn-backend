<?php

namespace App\Services\Platform\Contracts;

interface DnsLookup
{
    /**
     * @return array<int, string>
     */
    public function txtRecords(string $name): array;
}
