<?php

namespace Tests\Unit\Press;

use App\Press\PublicAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R6-03: only an address of the public internet passes. */
class PublicAddressTest extends TestCase
{
    public function test_public_ipv4_and_ipv6_pass(): void
    {
        foreach (['93.184.215.14', '8.8.8.8', '1.1.1.1', '172.15.255.255', '172.32.0.1', '100.63.255.255', '100.128.0.1', '2606:2800:21f:cb07:6820:80da:af6b:8b2c', '2a00:1450:4001:81b::200e'] as $address) {
            $this->assertTrue(PublicAddress::isPublic($address), $address);
        }
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        $list = ['127.0.0.1', '127.255.255.254', '10.0.0.5', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '100.64.0.1', '100.100.100.200', '0.0.0.0', '0.1.2.3',
            '224.0.0.1', '239.255.255.255', '240.0.0.1', '255.255.255.255', '192.0.2.1', '192.0.0.8', '198.18.0.1', '198.19.255.255', '198.51.100.7', '203.0.113.9', '192.88.99.1',
            '::', '::1', '::ffff:127.0.0.1', '::ffff:10.0.0.5', '::ffff:93.184.215.14', 'fe80::1', 'fd00::1', 'fc00::1', 'fd00:ec2::254', 'fec0::1', 'ff02::1', '2001:db8::1',
            '2002:7f00:1::1', '2002:5db8:d70e::1', '2001::1', '2001:1::1', '64:ff9b::7f00:1', '3fff::1', 'not-an-ip', '', '1.2.3', '999.1.1.1', '127.1', '0x7f.0.0.1', '2130706433'];

        return array_combine(array_map(fn ($a) => $a === '' ? '(empty)' : $a, $list), array_map(fn ($a) => [$a], $list));
    }

    #[DataProvider('refused')]
    public function test_refused_ranges(string $address): void
    {
        $this->assertFalse(PublicAddress::isPublic($address));
    }
}
