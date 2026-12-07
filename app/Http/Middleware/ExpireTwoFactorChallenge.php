<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A code form that was left open on a shared computer does not stay for the whole session:
 * after ten minutes the person who typed the password has to start again (R1-29).
 */
class ExpireTwoFactorChallenge
{
    public const SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if ($session->has('login.id') && now()->getTimestamp() - (int) $session->get('login.challenged_at', 0) > self::SECONDS) {
            $session->forget(['login.id', 'login.remember', 'login.challenged_at']);

            return redirect()->route('login')->with('status', 'The sign-in took too long. Please sign in again.');
        }

        return $next($request);
    }
}
