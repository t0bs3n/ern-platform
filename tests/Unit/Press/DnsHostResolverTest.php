<?php

namespace Tests\Unit\Press;

use App\Press\DnsHostResolver;
use PHPUnit\Framework\TestCase;

/** R6-03: the real lookup, with its lookup function replaced, so no name server is asked. */
class DnsHostResolverTest extends TestCase
{
    public function test_it_returns_a_and_aaaa_answers(): void
    {
        $asked = [];
        $resolver = new DnsHostResolver(function (string $host, int $type) use (&$asked) {
            $asked[] = [$host, $type];

            return $type === DNS_A
                ? [['host' => $host, 'type' => 'A', 'ip' => '93.184.215.14'], ['host' => $host, 'type' => 'A', 'ip' => '93.184.215.14'], ['type' => 'A', 'target' => 'ignored']]
                : [['host' => $host, 'type' => 'AAAA', 'ipv6' => '2606:2800:21f:cb07:6820:80da:af6b:8b2c']];
        });

        $this->assertSame(['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'], $resolver->addresses('press.example.org'));
        $this->assertSame([['press.example.org', DNS_A], ['press.example.org', DNS_AAAA]], $asked);
    }

    public function test_no_answer_is_empty(): void
    {
        $this->assertSame([], (new DnsHostResolver(fn () => false))->addresses('press.example.org'));
        $this->assertSame([], (new DnsHostResolver(fn () => []))->addresses('press.example.org'));
    }

    public function test_it_keeps_at_most_16_addresses(): void
    {
        $resolver = new DnsHostResolver(fn (string $host, int $type) => $type === DNS_A
            ? array_map(fn ($i) => ['ip' => '93.184.215.'.$i], range(1, 30)) : []);

        $this->assertCount(16, $resolver->addresses('press.example.org'));
    }

    public function test_it_never_calls_dns_without_the_closure_in_tests(): void
    {
        // The real function is the default only when no closure is given. A given closure is the only thing that is called.
        $calls = 0;
        $resolver = new DnsHostResolver(function () use (&$calls) {
            $calls++;

            return [];
        });
        $resolver->addresses('press.example.org');

        $this->assertSame(2, $calls);
    }
}
