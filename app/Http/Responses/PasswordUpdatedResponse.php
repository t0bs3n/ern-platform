<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\PasswordUpdateResponse as PasswordUpdateResponseContract;

class PasswordUpdatedResponse implements PasswordUpdateResponseContract
{
    public function toResponse($request): RedirectResponse
    {
        return redirect()->route('members.profile')->with('status', 'Your new password is saved. Your other sessions are signed out.');
    }
}
