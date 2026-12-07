<?php

namespace App\Http\Controllers;

use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;

/**
 * Two-factor sign-in of the signed-in member (R1-29): set up, confirm, recovery codes, new codes, switch off.
 * Fortify's actions do the work; the pages and the wording are ours. The key is shown only while a setup is
 * waiting for its first code, and the recovery codes only once, right after they were made. The codes never
 * go into the session: only a flag does.
 */
class TwoFactorController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $state = $user->hasEnabledTwoFactorAuthentication() ? 'on' : ($user->two_factor_secret !== null ? 'started' : 'off');

        $data = ['member' => $user, 'state' => $state, 'forced' => $user->mustUseTwoFactor()];

        if ($state === 'started') {
            $key = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
            $data['qrSvg'] = $user->twoFactorQrCodeSvg();
            $data['key'] = trim(chunk_split($key, 4, ' '));
        }

        return view('members.two-factor', $data);
    }

    /** Starts a setup, or starts it again with a fresh key. Does nothing while two-factor is on. */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('two-factor.show')->with('status', 'Two-factor sign-in is on.');
        }

        $enable($user, true);

        return redirect()->route('two-factor.show');
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $user = $request->user();

        if ($user->two_factor_secret === null || $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('two-factor.show');
        }

        $code = (string) preg_replace('/\s+/', '', Input::text($request->input('code')));
        if ($code === '') {
            return back()->withErrors(['code' => 'Enter the six-digit code from the app.']);
        }

        try {
            $confirm($user, $code);
        } catch (ValidationException) {
            return back()->withErrors(['code' => 'The code is not right. Check that the time on your phone is set automatically, then try the newest code.']);
        }

        $request->session()->put('two_factor.show_codes', true);

        return redirect()->route('two-factor.recovery-codes')->with('status', 'Two-factor sign-in is on.');
    }

    /** The recovery codes, once. A reload or a second visit sends the member back to the setup page. */
    public function recoveryCodes(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $request->session()->pull('two_factor.show_codes') || ! $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('two-factor.show')->with('status', 'Recovery codes are shown only once. Make new ones if you have lost them.');
        }

        return view('members.recovery-codes', ['codes' => $user->recoveryCodes()]);
    }

    public function regenerate(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('two-factor.show');
        }

        $generate($user);
        $request->session()->put('two_factor.show_codes', true);

        return redirect()->route('two-factor.recovery-codes')->with('status', 'New recovery codes are made. The old ones no longer work.');
    }

    public function disable(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        $disable($request->user());

        return redirect()->route('two-factor.show')->with('status', 'Two-factor sign-in is off.');
    }
}
