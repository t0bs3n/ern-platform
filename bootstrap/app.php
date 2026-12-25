<?php

use App\Conference\SubmissionForm;
use App\Http\Controllers\Admin\MyReviewsController;
use App\Http\Controllers\Admin\SubmissionDecisionController;
use App\Http\Controllers\AtlasReportController;
use App\Http\Controllers\ConcernController;
use App\Http\Controllers\SubmissionPageController;
use App\Http\Controllers\SubmitController;
use App\Http\Middleware\CleanBrokenInput;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RequireTwoFactorForAdmins;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StartSessionWithoutPrivateLinks;
use App\Support\OwnAddresses;
use App\Support\RefusedFirst;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
        // After it, so that its refusals carry the headers too. Before anything reads the input (R1-81).
        $middleware->append(CleanBrokenInput::class);

        // Answer only for the site's own address (APP_URL), never for the main domain or a
        // made-up host, and not for another subdomain (R1-72). Until the domain moves, also for the one temporary address
        // of docs/CUTOVER.md (R1-83). The framework skips this locally and in tests.
        $middleware->trustHosts(at: fn (): array => OwnAddresses::patterns(), subdomains: false);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A message between members is never kept in the session (R1-13), nor the lists a visitor moves or sends from the browser (R2-11, R2-12, R4-16).
        $exceptions->dontFlash(['contact_message', 'searches', 'slugs', 'ids']);
        // A concern report is never kept either (R1-17): the form shows its text again without the session.
        $exceptions->dontFlash([
            'concern_events', 'concern_event_other', 'concern_type', 'concern_type_other', 'concern_description',
            'concern_more', 'concern_first', 'concern_last', 'concern_email', 'concern_trap_hp',
        ]);
        // An abstract is never kept in the session either (R5-03): the form shows its text again without it.
        $exceptions->dontFlash(SubmissionForm::allFields());
        // A note about the atlas is never kept either (R9-24): the session row holds the IP address.
        $exceptions->dontFlash(AtlasReportController::FIELDS);
        // A ballot is never kept in the session (R8-13, docs/DATA_MODEL.md "Secret ballots" point 5): not the answer, not the ticks.
        $exceptions->dontFlash(['ballot_answer', 'ballot_candidates', 'ballot_abstain', 'ballot_end']);

        // Who may not see a record is not told whether it exists (R1-83).
        $exceptions->map(ModelNotFoundException::class, fn (ModelNotFoundException $e) => RefusedFirst::instead($e));

        // The form of the concern page can be open for hours. If its session ran out, the text typed so far is shown again
        // with a fresh token instead of the plain 419 page (R1-17). Only for a post from the site itself: a post from another
        // site gets the plain 419 page, so that it cannot put its words into this form.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && $request->routeIs('concern.send') && ConcernController::isSameSite($request)) {
                return ConcernController::expired($request);
            }
            // The same for the form of the atlas (R9-24). It checks itself whether the post comes from the site.
            if ($e->getStatusCode() === 419 && $request->routeIs('atlas.report.send')) {
                return AtlasReportController::expired($request);
            }
            // The same for the Submit tab (R5-03): an abstract is never lost to a timeout.
            if ($e->getStatusCode() === 419 && $request->routeIs('conferences.submit.send') && ConcernController::isSameSite($request)) {
                return SubmitController::expired($request);
            }

            // And for the page of a draft (R5-04), also only for a post from the site itself.
            if ($e->getStatusCode() === 419 && $request->routeIs('submissions.private.act') && ConcernController::isSameSite($request)) {
                return SubmissionPageController::expired($request);
            }

            // And for the member's page of a submission (R5-16): a signed-out member gets the text to copy.
            if ($e->getStatusCode() === 419 && $request->routeIs('submissions.mine.act') && ConcernController::isSameSite($request)) {
                return SubmissionPageController::expiredMine($request);
            }

            // And for the review form (R5-09): a long review is never lost to a timeout, also only for a post from the site itself.
            if ($e->getStatusCode() === 419 && $request->routeIs('admin.conference.reviews.update') && ConcernController::isSameSite($request)) {
                return MyReviewsController::expired($request);
            }

            // And for the decision form (R5-10): the feedback is never lost to a timeout, also only for a post from the site itself.
            if ($e->getStatusCode() === 419 && $request->routeIs('admin.conference.submissions.decision.update') && ConcernController::isSameSite($request)) {
                return SubmissionDecisionController::expired($request);
            }

            return null;
        });

        // The sign-in ran out while a long text was typed (R5-40). A current browser sends Sec-Fetch-Site: same-origin, so the
        // framework's CSRF check lets the post through and `auth` then refuses the guest. For exactly these three saves, from the
        // site itself, the typed text is shown read-only (the same pages as the 419 above, built from the post alone). Every other
        // request of a guest, and a post from another site, keeps the normal way to the sign-in page.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            // Only the browser's own word counts here: this answer exists for the post that the request check let through on that
            // header alone. A request without it is not guessed to be from the site.
            if ($request->expectsJson() || $request->headers->get('Sec-Fetch-Site') !== 'same-origin' || ! ConcernController::isSameSite($request)) {
                return null;
            }
            if ($request->routeIs('submissions.mine.act')) {
                return SubmissionPageController::expiredMine($request);
            }
            if ($request->routeIs('admin.conference.reviews.update')) {
                return MyReviewsController::signedOut($request);
            }
            if ($request->routeIs('admin.conference.submissions.decision.update')) {
                return SubmissionDecisionController::signedOut($request);
            }

            return null;
        });

        // A photo above the hosting's post limit (R8-17): the framework refuses it in its first middleware, before sign-in and
        // the session exist. A plain page would say only "413", so the member is sent back to the profile with the plain message.
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            if (! $request->isMethod('POST')) {
                return null;
            }
            if ($request->is('members/profile/photo')) {
                $redirect = redirect('/members/profile?photo=too-large');
            } elseif ($request->is('admin/conference/*/book') && preg_match('#\Aadmin/conference/([a-z0-9-]+)/book\z#', $request->path(), $found) === 1) {
                // The Book of Abstracts (R4-19, up to 40 MB): the same way back, to the page with the plain message.
                $redirect = redirect('/admin/conference/'.$found[1].'/book?file=too-large');
            } else {
                return null;
            }

            // This answer also comes before SecurityHeaders, so the headers are added here.
            return (new SecurityHeaders)->handle($request, fn () => $redirect);
        });

        // The framework answers "413 too large" in its own first middleware, before SecurityHeaders (which runs later in
        // the stack) is reached. That answer would then lack the private headers of "My lectures" (R3-23), where a
        // speaker's upload can be refused on a page whose address holds the private token. The same headers are added here.
        $exceptions->respond(function (SymfonyResponse $response, Throwable $e, Request $request): SymfonyResponse {
            if ($response->getStatusCode() === 413 && ! $response->headers->has('X-Frame-Options')) {
                return (new SecurityHeaders)->handle($request, fn () => $response);
            }

            return $response;
        });

        // Two people (or a double click) saved the same thing in the same second, and the database took only the first (R1-81). A form
        // that expects this answers itself; every other form of the admin area gets a plain sentence instead of an error page. The typed
        // text comes back, but nothing about members, submissions and reviews is put into the session.
        $exceptions->render(function (QueryException|DeadlockException $e, Request $request) {
            $same = $e instanceof UniqueConstraintViolationException;
            $gaveUp = $e instanceof DeadlockException || (string) $e->getCode() === '40001';
            if (! ($same || $gaveUp) || $request->isMethod('GET') || ! $request->is('admin/*') || ! $request->hasSession() || $request->expectsJson()) {
                return null;
            }
            Log::warning('Two saves at the same moment.', ['route' => $request->route()?->getName(), 'code' => $e->getCode()]);
            $back = redirect()->back()->with('status', $same
                ? 'Not saved. The same was saved a moment ago, perhaps by a double click. Check whether it is there, or try again.'
                : 'Nothing was changed. Somebody else was saving at the same moment. Please try again.');

            return $request->is('admin/members/*', 'admin/conference/reviews/*', 'admin/conference/*/submissions/*')
                ? $back : $back->withInput($request->except(['_token', '_method', 'preview', 'image', 'logo', 'slides', 'book']));
        });

        // R1-67: a 404 in JSON always says the same, so that nobody can tell a hidden record from one that does not exist.
        $exceptions->render(fn (HttpException $e, Request $request) => $e->getStatusCode() === 404 && ($request->is('api/*') || $request->expectsJson())
            ? response()->json(['message' => 'Not found.'], 404) : null);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
