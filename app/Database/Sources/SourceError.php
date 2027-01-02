<?php

namespace App\Database\Sources;

use RuntimeException;

/**
 * Why a source could not be asked (R2-15). Every message is fixed text with the source's name and
 * at most a status code: never the address asked, the contact address or a key. The framework's
 * own exceptions carry the full address with both, so they are never passed on as "previous".
 */
final class SourceError extends RuntimeException
{
    public static function notConfigured(string $source): self
    {
        return new self($source.' was not asked: the contact address for the public sources is not set.');
    }

    public static function timeout(string $source): self
    {
        return new self($source.' did not answer in time.');
    }

    /** No connection at all: no name lookup, refused, no certificate. Trying again alone may not help (R1-95). */
    public static function unreachable(string $source): self
    {
        return new self($source.' could not be reached from the server.');
    }

    public static function refused(string $source, int $status): self
    {
        return new self($source.' answered with error '.$status.'.');
    }

    public static function rateLimited(string $source): self
    {
        return new self($source.' asked us to wait; trying again on the next run.');
    }

    public static function outOfTime(string $source): self
    {
        return new self($source.' was stopped at the 5-minute limit; the search goes on in the next run.');
    }

    public static function unreadable(string $source): self
    {
        return new self($source.' sent an answer that could not be read.');
    }
}
