<?php

namespace App\Atlas;

/**
 * Where the platform's own copy of d3 lives (R9-17), for the atlas page only. The version is the name of the folder under
 * `public/vendor/d3/` and is written in the README there and in `docs/DECISIONS.md` section 1; a test fails when they differ.
 */
final class D3
{
    public const VERSION = '7.9.0';

    public static function folder(): string
    {
        return public_path('vendor/d3/'.self::VERSION);
    }

    public static function scriptUrl(): string
    {
        return '/vendor/d3/'.self::VERSION.'/d3.min.js';
    }
}
