<?php

namespace App\Press;

/**
 * The rules for the address of a press feed and of a press site (R6-02). Pure string logic: no name lookup, no request, no clock.
 * The same class is used again before every fetch (R6-03), which also looks up the host and checks the address it finds.
 * `check()` answers with a fixed sentence for the first rule that fails, or null.
 */
final class FeedAddress
{
    public const MAX_LENGTH = 2048;

    public const TOO_LONG = 'The address is too long. Use at most 2,048 characters.';

    public const NOT_PLAIN = 'Enter the address without spaces or special characters, as your browser shows it.';

    public const NOT_HTTPS = 'Enter an address that starts with https://.';

    public const USER = 'Leave out the user name and password. The platform reads only public feeds.';

    public const IP = 'Enter the name of the site, not an IP address.';

    public const PORT = 'Leave out the port number. Feeds are read only on the usual port.';

    public const LOCAL = 'This is a local or test address. Enter the public address of the feed.';

    public const NOT_HOST = 'Enter the full name of the site, for example https://news.example.org/feed.';

    public const OWN = 'This is an address of this platform. Enter the address of the press site.';

    private const LOCAL_ENDINGS = ['.local', '.localhost', '.internal', '.lan', '.home.arpa', '.test', '.example', '.invalid'];

    public static function check(string $url): ?string
    {
        if (strlen($url) > self::MAX_LENGTH) {
            return self::TOO_LONG;
        }
        if (preg_match('/^[\x21-\x7e]+$/D', $url) !== 1 || str_contains($url, '\\')) {
            return self::NOT_PLAIN;
        }
        if (! str_starts_with(strtolower($url), 'https://')) {
            return self::NOT_HTTPS;
        }

        $authority = self::authority($url);
        if (str_contains($authority, '@')) {
            return self::USER;
        }
        if (str_starts_with($authority, '[')) {
            return self::IP;
        }

        [$host, $port] = self::splitPort($authority);
        if ($port !== null && $port !== '443') {
            return self::PORT;
        }

        $host = strtolower($host);
        if ($host === 'localhost' || $host === 'localhost.') {
            return self::LOCAL;
        }
        if (self::isIpAddress($host)) {
            return self::IP;
        }
        if (! self::isFullHostName($host)) {
            return self::NOT_HOST;
        }
        foreach (self::LOCAL_ENDINGS as $ending) {
            if (str_ends_with($host, $ending)) {
                return self::LOCAL;
            }
        }

        $own = self::ownHost();
        if ($own !== null) {
            $bare = self::withoutWww($host);
            if ($bare === $own || str_ends_with($bare, '.'.$own)) {
                return self::OWN;
            }
        }

        return null;
    }

    /** Lower-case scheme and host, ":443" and the fragment removed, path and query as typed, a bare host gets "/". Only for an address that passed check(). */
    public static function normalize(string $url): string
    {
        $authority = self::authority($url);
        [$host] = self::splitPort($authority);
        $rest = substr($url, 8 + strlen($authority));
        $hash = strpos($rest, '#');
        if ($hash !== false) {
            $rest = substr($rest, 0, $hash);
        }
        // "https://a.org", "https://a.org/" and "https://a.org?x=1" are the same address as with the slash.
        if ($rest === '' || $rest[0] === '?') {
            $rest = '/'.$rest;
        }

        return 'https://'.strtolower($host).$rest;
    }

    /** The host in lower case, without the port and without a user part. An empty string when there is none. */
    public static function host(string $url): string
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return '';
        }

        return strtolower(self::splitPort(self::authority($url))[0]);
    }

    private static function authority(string $url): string
    {
        return preg_split('/[\/?#]/', substr($url, 8), 2)[0];
    }

    /** @return array{string, ?string} the host and the port ("" for a bare colon, null for none) */
    private static function splitPort(string $authority): array
    {
        $colon = strpos($authority, ':');
        if ($colon === false) {
            return [$authority, null];
        }

        return [substr($authority, 0, $colon), substr($authority, $colon + 1)];
    }

    /** An IP address in any form: dotted, short, one decimal number, hex. */
    private static function isIpAddress(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (preg_match('/^(?:[0-9]+|0x[0-9a-f]*)$/D', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function isFullHostName(string $host): bool
    {
        if ($host === '' || str_ends_with($host, '.') || ! str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }
        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (str_starts_with($label, 'xn--')) {
                return false;
            }
        }

        return preg_match('/^[a-z]{2,63}$/D', end($labels)) === 1;
    }

    private static function withoutWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** The host of APP_URL without a leading "www.", or null when it has none (the rule is then skipped). */
    private static function ownHost(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? self::withoutWww(strtolower($host)) : null;
    }
}
