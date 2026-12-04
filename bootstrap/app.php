<?php

use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Guests who open a member page go to sign-in; members who open sign-in go to the member area.
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo('/members');

        // The admin area (R0-08): signed in, and holding a role beyond member.
        // Every tab adds its own can:<gate> on top.
        $middleware->group('admin', ['auth', 'can:open-admin-area']);

        // Only the session cookie: CSRF protection stays on, without the XSRF-TOKEN cookie.
        $middleware->web(replace: [
            Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class => PreventRequestForgery::class,
        ]);
        // A new password ends every other signed-in session (the framework's AuthenticateSession):
        // whoever knew the old password is signed out at their next click.
        $middleware->web(append: [AuthenticateSession::class]);
        $middleware->append(SecurityHeaders::class);

        // Answer only for the site's own address (APP_URL), never for the main domain or a
        // made-up host. The framework skips this locally and in tests.
        $middleware->trustHosts();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A message between members is never kept in the session (R1-13).
        $exceptions->dontFlash(['contact_message']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
