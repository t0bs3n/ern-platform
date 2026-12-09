<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin without confirmed two-factor sign-in reaches only the setup pages, sign-out and the
 * password check until it is done (R1-29). It never answers 403 and never touches other members.
 */
class RequireTwoFactorForAdmins
{
    /** Route names an admin may always open: the setup itself, sign-out and the fresh password check. */
    private const ALLOWED = [
        'two-factor.show', 'two-factor.enable', 'two-factor.confirm', 'two-factor.recovery-codes',
        'logout', 'password.confirm', 'password.confirm.store',
        // The concern form is for everyone, also an admin who has not set up two-factor yet (R1-17).
        'concern', 'concern.send',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->mustUseTwoFactor() || $user->hasEnabledTwoFactorAuthentication()
            || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        return redirect()->route('two-factor.show');
    }
}
