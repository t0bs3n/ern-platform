<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse as FailedPasswordConfirmationResponseContract;

class FailedPasswordConfirmationResponse implements FailedPasswordConfirmationResponseContract
{
    public const MESSAGE = 'The password is not right.';

    public function toResponse($request): RedirectResponse
    {
        if ($request->wantsJson()) {
            throw ValidationException::withMessages(['password' => [self::MESSAGE]]);
        }

        return redirect()->route('password.confirm')->withErrors(['password' => self::MESSAGE]);
    }
}
