<?php

namespace App\Providers;

use App\Auth\Permissions;
use App\Database\SavedLibrary;
use App\Enums\Role;
use App\Models\User;
use App\Search\FulltextPublicationSearch;
use App\Search\LikePublicationSearch;
use App\Search\PublicationSearch;
use App\Support\Input;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The header shows a member's count of saved publications (R2-10).
        View::composer(['layouts.site', 'members.index', 'database.lists'], function ($view) {
            $user = auth()->user();
            $view->with('savedCount', $user && $user->can('use-member-area') ? app(SavedLibrary::class)->count($user) : null);
        });

        // One gate per area (R0-06). Templates use @can('<gate>'), routes use can:<gate>.
        foreach (Permissions::GATES as $gate => $roles) {
            Gate::define($gate, fn (User $user) => $user->hasRole(...$roles));
        }

        // Writing to another member through the directory (R1-13): never to oneself, only to listed members.
        Gate::define('contact-member', fn (User $sender, User $recipient) => $sender->hasRole(Role::Member)
            && ! $sender->is($recipient)
            && User::inDirectory()->whereKey($recipient->id)->exists());

        // Applications (R1-09): five sends an hour from one address on the internet,
        // three a day for one e-mail address. Every send counts, duplicates included.
        RateLimiter::for('join', fn (Request $request) => [
            Limit::perHour(5)->by('join-ip|'.$request->ip()),
            Limit::perDay(3)->by('join-mail|'.sha1(Str::lower(trim(Input::text($request->input('email')))))),
        ]);

        // Messages between members (R1-13): per sender, and per sender and recipient.
        RateLimiter::for('member-contact', fn (Request $request) => [
            Limit::perHour(5)->by('contact-hour|'.$request->user()?->id),
            Limit::perDay(20)->by('contact-day|'.$request->user()?->id),
            Limit::perDay(3)->by('contact-pair|'.$request->user()?->id.'|'.$request->route('slug')),
        ]);

        // The activation link (R1-11): ten requests a minute from one internet address.
        RateLimiter::for('activation', fn (Request $request) => Limit::perMinute(10)->by('activation|'.$request->ip()));

        // "Report a problem with this entry" (R2-14): five notes an hour per internet address.
        // The key lives in the cache only and is never stored with a note.
        RateLimiter::for('publication-report', fn (Request $request) => Limit::perHour(5)->by('report-ip|'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'))));

        // Sign-in, on top of Fortify's own lock (5 wrong tries per address and internet address):
        // one internet address cannot try a few passwords on many member addresses, and many
        // internet addresses together cannot try many passwords on one member address. The second
        // limit is high on purpose: a low one would let a stranger lock a member out (DECISIONS.md).
        RateLimiter::for('sign-in', fn (Request $request) => [
            Limit::perMinutes(10, 20)->by('sign-in-ip|'.$request->ip()),
            Limit::perHour(300)->by('sign-in-mail|'.sha1(Str::lower(trim(Input::text($request->input('email')))))),
        ]);

        // "Forgot your password?": per internet address, and per address asked for, so that
        // nobody can fill a member's inbox. Per hour, so that nobody can block a member's reset for long.
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perHour(10)->by('reset-ip|'.$request->ip()),
            Limit::perHour(3)->by('reset-mail|'.sha1(Str::lower(trim(Input::text($request->input('email')))))),
        ]);
    }
}
