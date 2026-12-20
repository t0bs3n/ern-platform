<?php

namespace App\Press;

/**
 * The one place that looks a host name up (R6-03). It answers DNS only and never judges the answer: the collector checks every
 * address with PublicAddress. Tests bind a fake, so no test asks a real name server.
 */
interface HostResolver
{
    /** @return list<string> the A and AAAA addresses of the host, at most 16; an empty list for no answer */
    public function addresses(string $host): array;
}
