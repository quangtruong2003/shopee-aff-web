<?php

namespace App\Services;

class ShopeeDns
{
    public function addresses(string $host): array
    {
        return array_values(array_filter(array_map(
            fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null,
            @dns_get_record($host.'.', DNS_A | DNS_AAAA) ?: [],
        )));
    }
}
