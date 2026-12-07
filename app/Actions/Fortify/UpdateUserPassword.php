<?php

namespace App\Actions\Fortify;

use App\Members\EndSessions;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

/** "Change password" under My details (R1-30): the member's own password only, never an id from the form. */
class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        // The current password first: a wrong one never causes a request to the leak service.
        Validator::make($input, [
            'current_password' => ['bail', 'required', 'string', 'current_password:web'],
        ], [
            'current_password.required' => 'Enter your password.',
            'current_password.string' => 'Enter your password.',
            'current_password.current_password' => 'The password is not right.',
        ])->validateWithBag('updatePassword');

        Validator::make($input, ['password' => $this->passwordRules()], $this->passwordMessages())->validateWithBag('updatePassword');

        // The model casts the password to a hash. The same user object the guard holds, so that the
        // session of this device stores the new hash at the end of the request and stays signed in.
        $user->forceFill(['password' => $input['password']])->save();

        $session = request()->session();
        $session->regenerate();
        app(EndSessions::class)->forUser($user, except: $session->getId());
    }
}
