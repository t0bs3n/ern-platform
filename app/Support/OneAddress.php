<?php

namespace App\Support;

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** The one field of the two forms "Send me my link again" (R3-16, R5-06, R1-82). The address is never put into the session. */
final class OneAddress
{
    public static function check(Request $request): ValidatorContract
    {
        $wrong = 'Enter an e-mail address, for example you@university.edu.';

        return Validator::make($request->only('email'), ['email' => ['required', 'string', 'max:255', 'email:rfc']], [
            'email.required' => 'This field is needed.', 'email.string' => $wrong, 'email.max' => $wrong, 'email.email' => $wrong,
        ]);
    }

    /** The address in one spelling. Only after the check has passed. */
    public static function from(ValidatorContract $checked): string
    {
        return Str::lower(trim((string) $checked->validated()['email']));
    }
}
