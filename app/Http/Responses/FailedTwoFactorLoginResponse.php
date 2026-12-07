<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;

/** Our wording for a wrong code or recovery code at sign-in (R1-29). */
class FailedTwoFactorLoginResponse implements FailedTwoFactorLoginResponseContract
{
    public const CODE_MESSAGE = 'The code is not right. Try the newest code from your app.';

    public const RECOVERY_MESSAGE = 'This recovery code is not right or was used before.';

    public const EXPIRED_MESSAGE = 'The sign-in took too long. Please sign in again.';

    public function toResponse($request): RedirectResponse
    {
        $recovery = $request->filled('recovery_code');
        $message = $recovery ? self::RECOVERY_MESSAGE : self::CODE_MESSAGE;

        if ($request->wantsJson()) {
            throw ValidationException::withMessages([$recovery ? 'recovery_code' : 'code' => [$message]]);
        }

        if (! $request->session()->has('login.id')) {
            return redirect()->route('login')->with('status', self::EXPIRED_MESSAGE);
        }

        return $recovery
            ? redirect()->route('two-factor.login', ['recovery' => 1])->withErrors(['recovery_code' => $message])
            : redirect()->route('two-factor.login')->withErrors(['code' => $message]);
    }
}
