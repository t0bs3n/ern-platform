<?php

namespace App\Support;

/** Text for XML (feeds): without the control characters XML forbids, which would break the feed. */
final class Xml
{
    public static function text(?string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u', '', (string) $value);
    }
}
