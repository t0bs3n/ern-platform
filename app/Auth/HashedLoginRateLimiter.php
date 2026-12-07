<?php

namespace App\Auth;

use App\Support\LimitKey;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

/**
 * The framework's lock at sign-in (5 wrong tries a minute per member address and internet address),
 * with a keyed hash instead of the readable "e-mail|address" key (R1-37). The numbers are unchanged.
 */
class HashedLoginRateLimiter extends LoginRateLimiter
{
    protected function throttleKey(Request $request): string
    {
        return LimitKey::for(
            'login',
            Str::transliterate(Str::lower((string) $request->input(Fortify::username()))),
            (string) $request->ip(),
        );
    }
}
