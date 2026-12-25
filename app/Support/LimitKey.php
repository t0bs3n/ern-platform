<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The one way to build the key of a rate limit (R1-37). A key never holds an internet address or
 * an e-mail address in plain form: the values go through an HMAC with the application key, so
 * nobody who reads the cache table can read them or guess them from a list. Only the purpose
 * (a fixed word such as "join-ip") stays readable.
 *
 * Changing APP_KEY resets all counters once. That is harmless.
 *
 * The plain-value helpers (network, email) are meant only as input for for().
 */
final class LimitKey
{
    /** The key for one purpose and the given values, for example for('join-ip', LimitKey::network($request)). */
    public static function for(string $purpose, string ...$parts): string
    {
        return $purpose.'|'.hash_hmac('sha256', implode("\n", $parts), (string) config('app.key'));
    }

    /**
     * A stored value (not a limit key) that names a network without holding it (R1-38): an HMAC with the
     * application key. The purpose is inside the hash, so it never equals the key of a limit. Only for
     * comparing "same network". A new application key makes old and new values incomparable.
     */
    public static function hash(string $purpose, string ...$parts): string
    {
        return hash_hmac('sha256', $purpose."\n".implode("\n", $parts), (string) config('app.key'));
    }

    /**
     * The network of the request (only for for()): the address for IPv4, the /56 block for IPv6
     * (one connection's range: many providers give a household 256 networks of /64, R1-86). An IPv4 address written as IPv6 (::ffff:1.2.3.4) is that IPv4 address.
     */
    public static function network(Request $request): string
    {
        $ip = (string) $request->ip();
        $bin = @inet_pton($ip);
        if (is_string($bin) && strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            $ip = (string) inet_ntop(substr($bin, 12));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip = bin2hex(substr((string) inet_pton($ip), 0, 7)).'::/56';
        }

        return $ip;
    }

    /** An e-mail address as typed, in one spelling (only for for()). */
    public static function email(mixed $value): string
    {
        return Str::lower(trim(Input::text($value)));
    }
}
