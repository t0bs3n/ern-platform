<?php

namespace App\Providers;

use App\Auth\HashedLoginRateLimiter;
use App\Auth\Permissions;
use App\Database\SavedLibrary;
use App\Enums\Role;
use App\Http\Controllers\AbstractClaimController;
use App\Http\Controllers\AtlasReportController;
use App\Http\Controllers\ConcernController;
use App\Http\Controllers\SubmissionPageController;
use App\Http\Controllers\SubmitController;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\User;
use App\Press\DnsHostResolver;
use App\Press\HostResolver;
use App\Search\FulltextPublicationSearch;
use App\Search\LikePublicationSearch;
use App\Search\PublicationSearch;
use App\Session\DatabaseSessionHandlerWithoutAddress;
use App\Support\Input;
use App\Support\LimitKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One saved library per request, so the save buttons of a page share one query (R2-10).
        $this->app->scoped(SavedLibrary::class);

        // The database search (R2-02): full-text on MySQL, LIKE on SQLite (DECISIONS: "Search").
        $this->app->bind(PublicationSearch::class, fn () => in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? new FulltextPublicationSearch
            : new LikePublicationSearch);

        // The one place that looks a press feed's host up (R6-03). Tests bind a fake, so no test asks a real name server.
        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // Leaked-password check (R1-36): at most 5 seconds, then the password is accepted (fails open).
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier($app[HttpFactory::class], 5));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The atlas tables name a work by one of these words, never by a class name (R9-03). Any other model in such a place is refused.
        Relation::enforceMorphMap(['publication' => Publication::class, 'abstract' => ConferenceAbstract::class]);

        // The session table keeps no internet address and no browser details (R1-37). The driver
        // keeps its name `database`, so .env and EndSessions stay as they are.
        Session::extend('database', fn ($app) => new DatabaseSessionHandlerWithoutAddress(
            $app['db']->connection($app['config']['session.connection']),
            $app['config']['session.table'],
            $app['config']['session.lifetime'],
            $app,
        ));

        // The header shows a member's count of saved publications (R2-10).
        View::composer(['layouts.site', 'members.index', 'database.lists'], function ($view) {
            $user = auth()->user();
            $view->with('savedCount', $user && $user->can('use-member-area') ? app(SavedLibrary::class)->count($user) : null);
        });

        // One gate per area (R0-06). Templates use @can('<gate>'), routes use can:<gate>.
        foreach (Permissions::GATES as $gate => $roles) {
            Gate::define($gate, fn (User $user) => $user->hasRole(...$roles));
        }

        // Writing to another member through the directory (R1-13): never to oneself, only to listed members
        // who accept messages (R1-54, R1-47: open to collaboration and "Members may write to me"; the refusal is the same 403 as for oneself).
        Gate::define('contact-member', fn (User $sender, User $recipient) => $sender->hasRole(Role::Member)
            && ! $sender->is($recipient)
            && $recipient->acceptsMessages()
            && User::inDirectory()->whereKey($recipient->id)->exists());

        // Applications (R1-09): five sends an hour from one address on the internet,
        // three a day for one e-mail address. Every send counts, duplicates included.
        // A member changes the profile photo (R8-17): 10 an hour per member, counted on every post. Never keyed by the file.
        RateLimiter::for('profile-photo', fn (Request $request) => Limit::perHour(10)
            ->by(LimitKey::for('profile-photo', (string) $request->user()?->id))
            ->response(fn (Request $request, array $headers) => redirect()->route('members.profile')
                ->withErrors(['photo' => 'You changed your photo ten times in the last hour. Please try again later.'])));

        // The search of the Database, and the feeds with the calendar (R1-45): 300 a minute per network each, for members too. Generous,
        // because a university or a conference hall is one network. Two counters, so that a program that reads the search does not
        // cut off the calendars in the same building.
        RateLimiter::for('database-search', fn (Request $request) => Limit::perMinute(300)
            ->by(LimitKey::for('database-search-net', LimitKey::network($request))));
        RateLimiter::for('public-feeds', fn (Request $request) => Limit::perMinute(300)
            ->by(LimitKey::for('public-feeds-net', LimitKey::network($request))));

        // "Add to calendar" for one entry of /events (R6-13): 60 a minute per network.
        RateLimiter::for('events-ics', fn (Request $request) => Limit::perMinute(60)
            ->by(LimitKey::for('events-ics-net', LimitKey::network($request))));

        // The one-click stop link of the saved-search e-mail (R6-07): GET and POST together, 30 a minute per network. Never keyed by the token.
        RateLimiter::for('saved-stop', fn (Request $request) => Limit::perMinute(30)
            ->by(LimitKey::for('saved-stop-net', LimitKey::network($request))));

        // Adding and removing talks of the personal agenda (R4-14): 60 a minute per member.
        RateLimiter::for('conference-agenda', fn (Request $request) => Limit::perMinute(60)
            ->by(LimitKey::for('agenda-member', (string) $request->user()?->id)));

        // Moving the agenda kept in the browser into the account (R4-15): 10 an hour per member, counted on every post.
        RateLimiter::for('conference-agenda-move', fn (Request $request) => Limit::perHour(10)
            ->by(LimitKey::for('agenda-move', (string) $request->user()?->id)));

        // "Add my agenda to my calendar" (R4-16): 10 a minute per member, and for a visitor 10 a minute per network, counted on every post.
        RateLimiter::for('conference-agenda-ics', fn (Request $request) => Limit::perMinute(10)
            ->by(LimitKey::for('agenda-ics-member', (string) $request->user()?->id)));
        RateLimiter::for('conference-agenda-ics-guest', fn (Request $request) => Limit::perMinute(10)
            ->by(LimitKey::for('agenda-ics-net', LimitKey::network($request))));

        // A member claims an abstract as its author (R4-35): 10 an hour per member, counted on every post.
        RateLimiter::for('abstract-claim', fn (Request $request) => Limit::perHour(10)
            ->by(LimitKey::for('abstract-claim', (string) $request->user()?->id))
            ->response(fn (Request $request, array $headers) => AbstractClaimController::tooMany($request)));

        RateLimiter::for('join', fn (Request $request) => [
            Limit::perHour(5)->by(LimitKey::for('join-ip', LimitKey::network($request))),
            self::perAddress(Limit::perDay(3), 'join-mail', $request),
        ]);

        // The concern form (R1-17): 10 posts an hour and 30 a day from one network, every post counted, the refused and the
        // robot's too. There is no limit for the whole site: someone could use it to keep real reports out. A refusal shows
        // the form again with what was typed (never through the session). The key never holds the network in plain form.
        $concernTooMany = fn (Request $request, array $headers) => ConcernController::tooMany($request, $headers);
        RateLimiter::for('concern', fn (Request $request) => [
            Limit::perHour(10)->by(LimitKey::for('concern-net', LimitKey::network($request)))->response($concernTooMany),
            Limit::perDay(30)->by(LimitKey::for('concern-net-day', LimitKey::network($request)))->response($concernTooMany),
        ]);

        // The proposal form (R3-14): a flood guard of 20 posts an hour per network, counting every post. The real limits
        // (3 an hour per network, 3 a day per address and member, 30 a day on the site) are counted by the controller
        // after validation, so that typing mistakes do not use them up. A refusal keeps what was typed.
        RateLimiter::for('lecture-proposal', fn (Request $request) => Limit::perHour(20)
            ->by(LimitKey::for('proposal-flood', LimitKey::network($request)))
            ->response(fn (Request $request, array $headers) => redirect()->route('teaching.propose')
                ->withInput()->withErrors(['limit' => self::tooMany($headers)])));

        // The Submit tab (R5-03): a flood guard of 60 posts an hour per network, counting every post (the preview and the
        // refused too). The real limits are counted by the controller after validation (App\Conference\SubmissionLimits), so
        // that typing mistakes do not use them up. A refusal shows the form again with what was typed, never through the session.
        RateLimiter::for('conference-submit', fn (Request $request) => Limit::perHour(60)
            ->by(LimitKey::for('submit-flood', LimitKey::network($request)))
            ->response(fn (Request $request, array $headers) => SubmitController::tooMany($request, $headers)));

        // The contact change and "Make a new private link" of a submission (R5-13): 30 posts an hour per person, the two routes together.
        RateLimiter::for('submission-contact', fn (Request $request) => Limit::perHour(30)
            ->by(LimitKey::for('submission-contact', (string) $request->user()?->id)));

        // The private link of a submission (R5-04): 60 requests a minute from one network, pages and actions together. Never keyed by
        // the token. A refusal on an open draft shows the form again with the text, never through the session.
        RateLimiter::for('submission-link', fn (Request $request) => Limit::perMinute(60)
            ->by(LimitKey::for('submission-link-net', LimitKey::network($request)))
            ->response(fn (Request $request, array $headers) => SubmissionPageController::tooMany($request, $headers)));

        // The member's page of a submission (R5-16): 60 requests a minute per member, pages and actions together. A refusal on an open
        // draft shows the form again with the text, as on the private link.
        RateLimiter::for('submission-mine', fn (Request $request) => Limit::perMinute(60)
            ->by(LimitKey::for('submission-mine', (string) $request->user()?->id))
            ->response(fn (Request $request, array $headers) => SubmissionPageController::tooMany($request, $headers)));

        // The teaching package (R3-09): 20 packages a minute from one network, and 30 on the whole site. A package is
        // at most about 25 MB (the speaker's slides, stored without compression), so 30 a minute keeps the temporary
        // disk use below 1 GB and still lets a seminar group start at once from different networks. A single file:
        // 60 a minute from one network. Keys through LimitKey, counted in the cache only, nothing is logged.
        RateLimiter::for('teaching-package', fn (Request $request) => [
            Limit::perMinute(20)->by(LimitKey::for('package-net', LimitKey::network($request))),
            Limit::perMinute(30)->by(LimitKey::for('package-site')),
        ]);
        RateLimiter::for('teaching-files', fn (Request $request) => Limit::perMinute(60)->by(LimitKey::for('package-file-net', LimitKey::network($request))));

        // "My lectures" (R3-15). The private link: 60 requests a minute from one network, pages and actions together.
        // Never keyed by the token. A member's own actions: 30 a minute per member.
        RateLimiter::for('my-lectures-link', fn (Request $request) => Limit::perMinute(60)->by(LimitKey::for('my-lectures-net', LimitKey::network($request))));
        RateLimiter::for('my-lectures-member', fn (Request $request) => Limit::perMinute(30)->by(LimitKey::for('my-lectures-member', (string) $request->user()?->id)));

        // "Send me my link again" (R3-16): 5 an hour per network and 2 an hour per typed address, counted on every post before
        // validation and lookup, so the count never depends on whether the address is known. Keys through LimitKey.
        // The site cap (50 e-mails a day) is counted in ProposalLinkResender, for e-mails really sent.
        RateLimiter::for('my-lectures-resend', function (Request $request) {
            $refuse = fn (Request $request, array $headers) => redirect('/teaching/my-lectures')->withErrors(['limit' => self::tooMany($headers)]);

            return [
                Limit::perHour(5)->by(LimitKey::for('my-lectures-resend-net', LimitKey::network($request)))->response($refuse),
                self::perAddress(Limit::perHour(2), 'my-lectures-resend-mail', $request)->response($refuse),
            ];
        });

        // "Send me my link again" for submissions (R5-06): the same limits as R3-16, counted on every post before validation and
        // lookup. Keys through LimitKey. The site cap (50 e-mails a day) is counted in SubmissionLinkResender, for e-mails really sent.
        RateLimiter::for('submission-resend', function (Request $request) {
            $refuse = fn (Request $request, array $headers) => redirect('/submissions/link')->withErrors(['limit' => self::tooMany($headers)]);

            return [
                Limit::perHour(5)->by(LimitKey::for('submission-resend-net', LimitKey::network($request)))->response($refuse),
                self::perAddress(Limit::perHour(2), 'submission-resend-mail', $request)->response($refuse),
            ];
        });

        // "Send a test to me" on an e-mail to all members (R8-05): five an hour per admin. The key holds no readable id.
        // The throttle runs before the permission check, so a wrong role is not counted: it always gets 403.
        RateLimiter::for('mailing-test', fn (Request $request) => $request->user()?->can('manage-members')
            ? Limit::perHour(5)
                ->by(LimitKey::for('mailing-test', (string) $request->user()->id))
                ->response(fn (Request $request, array $headers) => back()->with('status', 'You sent five tests in the last hour. Please try again later.'))
            : Limit::none());

        // "Collect now" on a press source (R6-03): six an hour per editor or admin, to protect the sources' servers and ours. The throttle runs
        // before the permission check, so a wrong role is not counted: it always gets 403.
        RateLimiter::for('press-fetch', fn (Request $request) => $request->user()?->can('edit-content')
            ? Limit::perHour(6)
                ->by(LimitKey::for('press-fetch', (string) $request->user()->id))
                ->response(fn (Request $request, array $headers) => redirect()->route('admin.content.press.sources.index')->with('status', 'You collected six times in the last hour. Please try again later.'))
            : Limit::none());

        // The download of the accepted abstracts (R5-15): ten an hour per account. As above, a wrong role always gets 403.
        RateLimiter::for('submission-export', fn (Request $request) => $request->user()?->can('manage-conference')
            ? Limit::perHour(10)
                ->by(LimitKey::for('submission-export', (string) $request->user()->id))
                ->response(fn (Request $request, array $headers) => redirect()->to('/'.dirname($request->path()))->with('status', 'You downloaded this file ten times in the last hour. Please try again later.'))
            : Limit::none());

        // The member directory and the researcher pages (R1-48): 120 pages a minute per member, the two together, so that one account
        // cannot copy the whole directory quickly. The photos on these pages do not count.
        RateLimiter::for('member-directory', fn (Request $request) => Limit::perMinute(120)
            ->by(LimitKey::for('member-directory', (string) $request->user()?->id)));

        // Messages between members (R1-13): per sender, and per sender and recipient.
        RateLimiter::for('member-contact', fn (Request $request) => [
            Limit::perHour(5)->by('contact-hour|'.$request->user()?->id),
            Limit::perDay(20)->by('contact-day|'.$request->user()?->id),
            Limit::perDay(3)->by(LimitKey::for('contact-pair', (string) $request->user()?->id, Input::text($request->route('slug')))),
        ]);

        // The activation link (R1-11): ten requests a minute from one network.
        RateLimiter::for('activation', fn (Request $request) => Limit::perMinute(10)->by(LimitKey::for('activation', LimitKey::network($request))));

        // "Report a problem with this entry" (R2-14): five notes an hour per network.
        // The key lives in the cache only and is never stored with a note.
        RateLimiter::for('publication-report', fn (Request $request) => Limit::perHour(5)->by(LimitKey::for('report-ip', LimitKey::network($request)))
            // The form of the atlas (R9-24) keeps the text. The one of the Database answers with the plain page.
            ->response(fn (Request $request, array $headers) => $request->routeIs('atlas.report.send') ? AtlasReportController::tooMany($request)->withHeaders($headers) : throw new ThrottleRequestsException('Too Many Attempts.', null, $headers)));

        // "Forgot your password?": per network, and per address asked for, so that
        // nobody can fill a member's inbox (all spellings that find one account count as one, R1-72). Per hour, so that nobody can block a member's reset for long.
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perHour(10)->by(LimitKey::for('reset-ip', LimitKey::network($request))),
            LimitKey::email($request->input('email')) === '' ? Limit::none()
                : Limit::perHour(3)->by(LimitKey::for('reset-mail', ...resolve(HashedLoginRateLimiter::class)->identity(HashedLoginRateLimiter::address($request)))),
        ]);

        // The form behind the link (R1-46): per network, so that nobody can try links by the thousand.
        RateLimiter::for('password-reset-save', fn (Request $request) => Limit::perHour(20)->by(LimitKey::for('reset-save', LimitKey::network($request))));

        // The scheduler by web address (R0-11): ten calls a minute per network. The route has
        // no session, so the network is the only thing to count by (keyed hash, R1-37).
        RateLimiter::for('run-schedule', fn (Request $request) => Limit::perMinute(10)->by(LimitKey::for('run-schedule', LimitKey::network($request))));

        // The code at sign-in (R1-29): per account that typed the right password, 5 a minute and 50 a day.
        // A guessed code needs about 330,000 tries; 50 a day keeps that out of reach. Someone who knows the
        // password can slow the real member down for a day at most; a password reset clears the counter.
        RateLimiter::for('two-factor', function (Request $request) {
            $key = FortifyServiceProvider::twoFactorLimitKey($request);
            $answer = function (Request $request, array $headers) {
                $seconds = (int) ($headers['Retry-After'] ?? 60);
                if ($seconds <= 5400) {
                    $minutes = max(1, (int) ceil($seconds / 60));
                    $wait = $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
                } else {
                    $wait = (int) ceil($seconds / 3600).' hours';
                }
                $recovery = $request->filled('recovery_code');

                return redirect()->route('two-factor.login', $recovery ? ['recovery' => 1] : [])
                    ->withErrors([$recovery ? 'recovery_code' : 'code' => 'Too many wrong codes. Please try again in '.$wait.'.']);
            };

            return [
                Limit::perMinute(5)->by('minute|'.$key)->response($answer),
                Limit::perDay(50)->by('day|'.$key)->response($answer),
            ];
        });

        // Confirming the setup (R1-29): five tries in ten minutes per member, like the fresh password check.
        RateLimiter::for('two-factor-setup', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('two-factor-setup|'.$request->user()?->id)
            ->response(function (Request $request, array $headers) {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

                return redirect()->route('two-factor.show')->withErrors([
                    'code' => 'Too many tries. Please try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.',
                ]);
            }));

        // The fresh password check (R1-28): five tries in ten minutes per signed-in member.
        // Someone at an admin's open computer cannot guess on; only the account's own session can be slowed.
        RateLimiter::for('password-confirm', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('password-confirm|'.$request->user()?->id)
            ->response(function (Request $request, array $headers) {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

                return redirect()->route('password.confirm')->withErrors([
                    'password' => 'Too many tries. Please try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.',
                ]);
            }));

        // Change password and "Sign out my other sessions" (R1-30): five tries in ten minutes per signed-in member,
        // so that someone at an open computer cannot guess the current password on. Never blocks sign-in.
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('password-change|'.$request->user()?->id)
            ->response(fn (Request $request, array $headers) => redirect()->route('members.profile')
                ->withErrors(['current_password' => self::tooMany($headers)], 'updatePassword')));
        // The page of an open General Assembly asks its state every 15 seconds (R8-09): 20 a minute per member.
        RateLimiter::for('assembly-state', fn (Request $request) => Limit::perMinute(20)
            ->by(LimitKey::for('assembly-state', (string) $request->user()?->id)));
        // "I am present" and "I am leaving the assembly" (R8-10): 10 a minute per member.
        RateLimiter::for('assembly-presence', fn (Request $request) => Limit::perMinute(10)
            ->by(LimitKey::for('assembly-presence', (string) $request->user()?->id)));
        // Casting a ballot (R8-13): 10 a minute per member. The key holds the member through the HMAC and never a choice.
        RateLimiter::for('assembly-ballot', fn (Request $request) => Limit::perMinute(10)
            ->by(LimitKey::for('ballot', (string) $request->user()?->id)));
        RateLimiter::for('other-sessions', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('other-sessions|'.$request->user()?->id)
            ->response(fn (Request $request, array $headers) => redirect()->route('members.profile')
                ->withErrors(['password' => self::tooMany($headers)], 'otherSessions')));
    }

    /** @param  array<string, mixed>  $headers */
    public static function tooMany(array $headers): string
    {
        $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

        return 'Too many tries. Please try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.';
    }

    /** A limit per typed address. An empty field is nobody's address: counted, all visitors who forget it would share one counter (R1-86). */
    private static function perAddress(Limit $limit, string $purpose, Request $request): Limit
    {
        $address = LimitKey::email($request->input('email'));

        return $address === '' ? Limit::none() : $limit->by(LimitKey::for($purpose, $address));
    }
}
