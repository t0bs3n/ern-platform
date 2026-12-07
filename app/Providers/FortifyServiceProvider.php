<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Responses\FailedPasswordConfirmationResponse;
use App\Http\Responses\FailedTwoFactorLoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasswordConfirmedResponse;
use App\Http\Responses\PasswordResetResponse;
use App\Http\Responses\PasswordUpdatedResponse;
use App\Http\Responses\ResetLinkRequestedResponse;
use App\Models\User;
use App\Support\Input;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse as FailedPasswordConfirmationResponseContract;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse as PasswordConfirmedResponseContract;
use Laravel\Fortify\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Laravel\Fortify\Contracts\PasswordUpdateResponse as PasswordUpdateResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Our routes are in routes/web.php, so only sign-in, sign-out, password reset, the fresh password check
        // two-factor sign-in (the code at sign-in and its setup, R1-29) and the password change (R1-30) exist.
        Fortify::ignoreRoutes();

        // A reset request answers the same whether or not the address belongs to a member.
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, ResetLinkRequestedResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, ResetLinkRequestedResponse::class);
        $this->app->bind(PasswordResetResponseContract::class, PasswordResetResponse::class);
        $this->app->bind(PasswordUpdateResponseContract::class, PasswordUpdatedResponse::class);
        $this->app->bind(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->bind(PasswordConfirmedResponseContract::class, PasswordConfirmedResponse::class);
        $this->app->bind(FailedPasswordConfirmationResponseContract::class, FailedPasswordConfirmationResponse::class);
        $this->app->bind(FailedTwoFactorLoginResponseContract::class, FailedTwoFactorLoginResponse::class);
    }

    public function boot(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        // The code form lives only ten minutes (ExpireTwoFactorChallenge): note when the challenge began.
        Event::listen(TwoFactorAuthenticationChallenged::class, fn () => session()->put('login.challenged_at', now()->getTimestamp()));

        Fortify::loginView(fn () => view('auth.sign-in'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::twoFactorChallengeView(fn (Request $request) => view('auth.two-factor-challenge', ['recovery' => $request->boolean('recovery')]));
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

            // Wrong passwords from one network are limited (on top of Fortify's lock per address and
            // network). Only wrong ones count: members signing in on a shared university network are
            // never blocked by each other, and nobody can lock a member out from elsewhere.
            $network = self::networkKey($request);
            if (RateLimiter::tooManyAttempts($network, self::WRONG_TRIES)) {
                $minutes = max(1, (int) ceil(RateLimiter::availableIn($network) / 60));
                throw ValidationException::withMessages([
                    'email' => 'Too many wrong passwords from your network. Please try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.',
                ]);
            }

            $user = User::where('email', Str::lower(Input::text($request->input('email'))))->first();

            if ($user === null || $user->password === null || ! $user->isApproved()) {
                // Check the password against a stand-in, so that the answer takes as long as for a
                // member: otherwise the time would tell which addresses belong to members.
                Hash::check(Input::text($request->input('password')), self::standInHash());
                RateLimiter::hit($network, self::WRONG_TRIES_MINUTES * 60);

                return null;
            }

            if (! Hash::check((string) $request->input('password'), $user->password)) {
                RateLimiter::hit($network, self::WRONG_TRIES_MINUTES * 60);

                return null;
            }

            return $user;
        });
    }

    /** Wrong passwords allowed from one network within WRONG_TRIES_MINUTES. */
    public const WRONG_TRIES = 30;

    public const WRONG_TRIES_MINUTES = 10;

    /** The network of a request: the address for IPv4, the /64 block for IPv6 (one connection's range). */
    public static function networkKey(Request $request): string
    {
        $ip = (string) $request->ip();
        // An IPv4 address written as IPv6 (::ffff:1.2.3.4) is that IPv4 address, not one big network.
        $bin = @inet_pton($ip);
        if (is_string($bin) && strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            $ip = (string) inet_ntop(substr($bin, 12));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip = bin2hex(substr((string) inet_pton($ip), 0, 8)).'::/64';
        }

        return 'sign-in-wrong|'.$ip;
    }

    /**
     * Who a wrong code counts against (R1-29): the account that typed the right password (its id is in the
     * session), otherwise the network, hashed so that no plain address stays in the cache.
     */
    public static function twoFactorLimitKey(Request $request): string
    {
        $id = $request->hasSession() ? $request->session()->get('login.id') : null;

        return $id !== null
            ? 'user|'.$id
            : 'net|'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
    }

    /**
     * The two cache keys of the 'two-factor' limiter for one account. The framework stores a named
     * limit under md5(limiter name + key). One place, so that the limiter and the clearing on a password
     * reset cannot drift apart.
     *
     * @return list<string>
     */
    public static function twoFactorLimitCacheKeys(int $userId): array
    {
        $key = 'user|'.$userId;

        return [md5('two-factor'.'minute|'.$key), md5('two-factor'.'day|'.$key)];
    }

    /** A hash of a random password, made once and kept, with the same cost as real ones. */
    private static function standInHash(): string
    {
        return Cache::rememberForever('sign-in-stand-in-hash|'.config('hashing.bcrypt.rounds'), fn () => Hash::make(Str::random(40)));
    }
}
