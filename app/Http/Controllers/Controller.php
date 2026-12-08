<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /** The address the person came from, but only if it is on this site, without its #anchor. Otherwise the fallback. */
    protected function previousOnThisSite(string $fallback): string
    {
        $previous = url()->previous($fallback);
        $own = url('/');

        return str_starts_with($previous, $own.'/') || $previous === $own
            ? strtok($previous, '#')
            : $fallback;
    }
}
