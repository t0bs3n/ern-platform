<?php

namespace App\Support;

/**
 * A form or address value as plain text. A forged list ("email[]=x") becomes an empty string
 * instead of crashing the page before validation could refuse it (review of December 2026).
 */
final class Input
{
    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /** An id from a hidden field; 0, which no row has, when it is anything else. */
    public static function number(mixed $value): int
    {
        $text = self::text($value);

        return preg_match('/\A[1-9]\d{0,17}\z/', $text) === 1 ? (int) $text : 0;
    }
}
