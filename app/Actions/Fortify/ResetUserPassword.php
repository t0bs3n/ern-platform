<?php

namespace App\Actions\Fortify;

use App\Mail\PasswordWasReset;
use App\Members\EndSessions;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Throwable;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, ['password' => $this->passwordRules()], $this->passwordMessages())->validate();

        // The model casts the password to a hash.
        // Somebody with the old password may have asked for another e-mail address: that request ends too (R1-86).
        $user->forceFill(['password' => $input['password'], 'pending_email' => null, 'pending_email_requested_at' => null])->save();

        // A new password starts the code counters of this member afresh (R1-29), so that someone who
        // used up the tries with a stolen password cannot keep the real member out. Two-factor stays on.
        foreach (FortifyServiceProvider::twoFactorLimitCacheKeys($user->id) as $key) {
            RateLimiter::clear($key);
        }

        // Every session of this member ends (R1-30): the reset runs as a guest, so none of them is the person's own.
        app(EndSessions::class)->forUser($user);

        // A fixed notice to the account's own address (R1-36). It repeats nothing typed. The reset
        // stands even if the e-mail cannot be sent.
        try {
            Mail::to($user->email)->send(new PasswordWasReset($user, CarbonImmutable::now('UTC')));
        } catch (Throwable $e) {
            Log::warning('The notice about a new password could not be sent.', ['member' => $user->id, 'error' => $e::class]);
        }
    }
}
