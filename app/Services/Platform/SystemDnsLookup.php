<?php

namespace App\Services\Platform;

use App\Services\Platform\Contracts\DnsLookup;

class SystemDnsLookup implements DnsLookup
{
    public function txtRecords(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (array $record) => trim((string) ($record['txt'] ?? ''), "\"' "),
            $records,
        )));
    }
}
