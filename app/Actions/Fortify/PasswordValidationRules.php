<?php

namespace App\Actions\Fortify;

use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * At least 12 characters, and the framework's leaked-password check (SEC-12, R1-36). Only the first
     * five characters of a SHA-1 hash go to Have I Been Pwned; if it cannot be reached the password is accepted.
     * The order matters: a short password, or two that differ, never leaves the server.
     *
     * @return array<int, mixed>
     */
    protected function passwordRules(): array
    {
        return ['bail', 'required', 'string', 'min:12', 'confirmed', Password::min(12)->uncompromised()];
    }

    /**
     * @return array<string, string>
     */
    protected function passwordMessages(): array
    {
        return [
            'password.required' => 'Choose a password of at least 12 characters.',
            'password.string' => 'Choose a password of at least 12 characters.',
            'password.min' => 'Choose a password of at least 12 characters.',
            'password.confirmed' => 'The two passwords differ.',
            'password.password.uncompromised' => 'This password has appeared in a data leak. Choose another one.',
        ];
    }
}
