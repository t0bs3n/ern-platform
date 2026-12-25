<?php

namespace App\Support;

/**
 * The addresses the site answers for (R1-72, R1-83): the one in APP_URL and, until the domain has moved, one temporary address
 * (`ERN_TEMPORARY_HOST`, docs/CUTOVER.md). The temporary one must lie below the site's own address, so that a typing mistake
 * never lets the site answer for somebody else's.
 */
final class OwnAddresses
{
    /** @return list<string> patterns for the framework's trusted hosts */
    public static function patterns(): array
    {
        return array_map(fn (string $host) => '^'.preg_quote($host).'$', self::hosts());
    }

    /** Whether a page at this host is one of the site's own. */
    public static function has(string $host): bool
    {
        return in_array(strtolower($host), self::hosts(), true);
    }

    /** Whether an address leads to this site, with or without "www.": after the move the links to the old website do (R1-86). */
    public static function isOwnDomain(string $url): bool
    {
        $bare = static fn (string $host): string => (string) preg_replace('/^www\./', '', strtolower($host));

        return $bare((string) parse_url($url, PHP_URL_HOST)) === $bare((string) self::own());
    }

    /** @return list<string> */
    private static function hosts(): array
    {
        return array_values(array_filter([self::own(), self::temporaryIsUsable() ? self::temporary() : null]));
    }

    /** True when nothing is set too. */
    public static function temporaryIsFine(): bool
    {
        return self::temporary() === '' || self::temporaryIsUsable();
    }

    private static function temporaryIsUsable(): bool
    {
        $own = self::own();

        return $own !== null && preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.'.preg_quote($own, '/').'\z/', self::temporary()) === 1;
    }

    private static function temporary(): string
    {
        return strtolower(trim((string) config('ern.temporary_host')));
    }

    private static function own(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
