<?php

namespace App\Actions\Fortify;

use App\Members\EndSessions;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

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
        $user->forceFill(['password' => $input['password']])->save();

        // A new password starts the code counters of this member afresh (R1-29), so that someone who
        // used up the tries with a stolen password cannot keep the real member out. Two-factor stays on.
        foreach (FortifyServiceProvider::twoFactorLimitCacheKeys($user->id) as $key) {
            RateLimiter::clear($key);
        }

        // Every session of this member ends (R1-30): the reset runs as a guest, so none of them is the person's own.
        app(EndSessions::class)->forUser($user);
    }
}
