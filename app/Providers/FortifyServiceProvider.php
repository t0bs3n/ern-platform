<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasswordResetResponse;
use App\Http\Responses\ResetLinkRequestedResponse;
use App\Models\User;
use App\Support\Input;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Our routes are in routes/web.php, so only sign-in, sign-out and password reset exist.
        Fortify::ignoreRoutes();

        // A reset request answers the same whether or not the address belongs to a member.
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, ResetLinkRequestedResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, ResetLinkRequestedResponse::class);
        $this->app->bind(PasswordResetResponseContract::class, PasswordResetResponse::class);
        $this->app->bind(LogoutResponseContract::class, LogoutResponse::class);
    }

    public function boot(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        Fortify::loginView(fn () => view('auth.sign-in'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', [
            'token' => $request->route('token'),
            'email' => Input::text($request->query('email', '')),
        ]));

        // Only approved members with a password sign in. Everyone else gets the same
        // answer as for a wrong password, so the form does not reveal who is a member.
        Fortify::authenticateUsing(function (Request $request): ?User {
            // No "remember me": only the session cookie may be set (docs/DECISIONS.md).
            // Fortify reads it from the form (or JSON body) and the address alike, so it goes from both.
            $request->request->remove('remember');
            $request->query->remove('remember');

            $user = User::where('email', Str::lower(Input::text($request->input('email'))))->first();

            if ($user === null || $user->password === null || ! $user->isApproved()) {
                // Check the password against a stand-in, so that the answer takes as long as for a
                // member: otherwise the time would tell which addresses belong to members.
                Hash::check(Input::text($request->input('password')), self::standInHash());

                return null;
            }

            return Hash::check((string) $request->input('password'), $user->password) ? $user : null;
        });
    }

    /** A hash of a random password, made once and kept, with the same cost as real ones. */
    private static function standInHash(): string
    {
        return Cache::rememberForever('sign-in-stand-in-hash|'.config('hashing.bcrypt.rounds'), fn () => Hash::make(Str::random(40)));
    }
}
