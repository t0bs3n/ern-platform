<?php

namespace App\Press;

use Closure;

/**
 * The real lookup: PHP's dns_get_record for A and AAAA. The lookup function can be replaced in the constructor (a test passes a
 * closure), so a test never reaches a name server. Only the `ip` and `ipv6` values of the answer are read.
 */
final class DnsHostResolver implements HostResolver
{
    public const MAX_ADDRESSES = 16;

    /** @param (Closure(string, int): (array<int, array<string, mixed>>|false))|null $lookup */
    public function __construct(private readonly ?Closure $lookup = null) {}

    public function addresses(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $key) {
            $records = $this->lookup($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (is_array($record) && isset($record[$key]) && is_string($record[$key]) && $record[$key] !== '') {
                    $addresses[] = $record[$key];
                }
            }
        }

        return array_slice(array_values(array_unique($addresses)), 0, self::MAX_ADDRESSES);
    }

    /** @return array<int, array<string, mixed>>|false */
    private function lookup(string $host, int $type): array|false
    {
        if ($this->lookup !== null) {
            return ($this->lookup)($host, $type);
        }

        return @dns_get_record($host, $type);
    }
}
