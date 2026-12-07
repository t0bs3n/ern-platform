<?php

use Laravel\Fortify\Features;

// Sign-in for members (R0-05). Our own routes live in routes/web.php under /members,
// because Fortify's own routes are switched off in FortifyServiceProvider.
// Public registration is off: membership goes through the application (R1-09).

return [

    'guard' => 'web',

    'passwords' => 'users',

    'username' => 'email',

    'email' => 'email',

    'lowercase_usernames' => true,

    // Where a member lands after signing in.
    'home' => '/members',

    'prefix' => '',

    'domain' => null,

    'middleware' => ['web'],

    // null: Fortify's own lock applies (5 failed attempts per e-mail address and IP,
    // then 60 seconds), and it answers with a normal form error instead of a bare 429 page.
    'limiters' => [
        'login' => null,
        // Documentation only: our own routes in routes/web.php use the 'two-factor' limiter
        // defined in AppServiceProvider (the code at sign-in, R1-29).
        'two-factor' => 'two-factor',
    ],

    'views' => true,

    'features' => [
        Features::resetPasswords(),
        // The password change under My details (R1-30). Our route is in routes/web.php (Fortify's are ignored).
        Features::updatePasswords(),
        // Two-factor sign-in (R1-29): required for admins, optional for everyone else. 'confirm' makes
        // a new setup count only after the member typed one right code. 'confirmPassword' only documents
        // intent: our routes in routes/web.php add 'password.confirm' themselves, because Fortify's own
        // routes are ignored. The window and the key length stay at Fortify's defaults.
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]),
    ],

];
