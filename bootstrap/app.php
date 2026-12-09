<?php

use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RequireTwoFactorForAdmins;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StartSessionWithoutPrivateLinks;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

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
            // The address of a speaker's private link is never kept as the previous address (R3-15).
            StartSession::class => StartSessionWithoutPrivateLinks::class,
        ]);
        // A new password ends every other signed-in session (the framework's AuthenticateSession):
        // whoever knew the old password is signed out at their next click.
        // After it comes the two-factor gate (R1-29): an admin without two-factor reaches only the setup page.
        // It runs right before the models of an address are looked up, so that an admin without two-factor
        // learns nothing from a 404 either.
        $middleware->web(append: [AuthenticateSession::class, RequireTwoFactorForAdmins::class]);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequireTwoFactorForAdmins::class);
        $middleware->append(SecurityHeaders::class);

        // Answer only for the site's own address (APP_URL), never for the main domain or a
        // made-up host. The framework skips this locally and in tests.
        $middleware->trustHosts();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A message between members is never kept in the session (R1-13), nor the lists a visitor moves from the browser (R2-11, R2-12).
        $exceptions->dontFlash(['contact_message', 'searches', 'slugs']);

        // The framework answers "413 too large" in its own first middleware, before SecurityHeaders (which runs later in
        // the stack) is reached. That answer would then lack the private headers of "My lectures" (R3-23), where a
        // speaker's upload can be refused on a page whose address holds the private token. The same headers are added here.
        $exceptions->respond(function (SymfonyResponse $response, Throwable $e, Request $request): SymfonyResponse {
            if ($response->getStatusCode() === 413 && ! $response->headers->has('X-Frame-Options')) {
                return (new SecurityHeaders)->handle($request, fn () => $response);
            }

            return $response;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
