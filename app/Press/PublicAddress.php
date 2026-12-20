<?php

namespace App\Press;

/**
 * The rule for the internet address a press feed's host resolved to (R6-03): only an address of the public internet passes.
 * Pure logic, no lookup. The collector asks it about every address the lookup returned, so a fake lookup in a test can never skip it.
 *
 * IPv4: refused are "this network", private, shared (carrier), loopback, link-local (also the cloud metadata address), protocol
 * and documentation blocks, 6to4 relay, benchmarking, multicast and reserved (with the broadcast address).
 * IPv6: only global unicast (2000::/3) passes, minus the protocol blocks (2001::/23, which holds Teredo), the documentation
 * ranges and 2002::/16 (6to4 carries any IPv4 address). So ::, ::1, IPv4 written as IPv6 (::ffff:0:0/96), NAT64, unique-local,
 * link-local, site-local and multicast fall out by not being in the allowed range.
 */
final class PublicAddress
{
    /** @var list<string> IPv4 blocks as "address/bits" */
    private const REFUSED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** @var list<string> inside 2000::/3 but refused */
    private const REFUSED_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public static function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        // A second opinion from PHP itself (8.2 and later).
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            foreach (self::REFUSED_V4 as $block) {
                if (self::inBlock($packed, $block)) {
                    return false;
                }
            }

            return true;
        }

        if (! self::inBlock($packed, '2000::/3')) {
            return false;
        }
        foreach (self::REFUSED_V6 as $block) {
            if (self::inBlock($packed, $block)) {
                return false;
            }
        }

        return true;
    }

    private static function inBlock(string $packed, string $block): bool
    {
        [$network, $bits] = explode('/', $block);
        $base = inet_pton($network);
        $bits = (int) $bits;
        if ($base === false || strlen($base) !== strlen($packed)) {
            return false;
        }
        $whole = intdiv($bits, 8);
        if ($whole > 0 && substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }
}
