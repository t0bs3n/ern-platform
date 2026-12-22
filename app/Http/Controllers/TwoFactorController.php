<?php

namespace App\Http\Controllers;

use App\Members\EndSessions;
use App\Models\User;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $state = $user->hasEnabledTwoFactorAuthentication() ? 'on' : ($this->startedHere($request) ? 'started' : 'off');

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

        // Under the lock of the member's row, like confirm(): a new key never slips in under a setup that is just being confirmed.
        // The mark is taken under it too, so it always stands for the key that this session made.
        $mark = DB::transaction(function () use ($user, $enable): ?string {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($locked->hasEnabledTwoFactorAuthentication()) {
                return null;
            }
            $enable($locked, true);

            return self::mark($locked);
        });
        $user->refresh();
        if ($mark === null) {
            return redirect()->route('two-factor.show')->with('status', 'Two-factor sign-in is on.');
        }

        $request->session()->put('two_factor.setup', $mark);

        return redirect()->route('two-factor.show');
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication() || ! $this->startedHere($request)) {
            return $this->startAgain($user);
        }

        $code = (string) preg_replace('/\s+/', '', Input::text($request->input('code')));
        if ($code === '') {
            return back()->withErrors(['code' => 'Enter the six-digit code from the app.']);
        }

        try {
            $confirmed = DB::transaction(function () use ($request, $user, $confirm, $code): bool {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                if ($locked->hasEnabledTwoFactorAuthentication() || ! $this->startedHere($request, $locked)) {
                    return false;
                }
                $confirm($locked, $code);

                return true;
            });
        } catch (ValidationException) {
            return back()->withErrors(['code' => 'The code is not right. Check that the time on your phone is set automatically, then try the newest code.']);
        }
        $user->refresh();
        if (! $confirmed) {
            return $this->startAgain($user);
        }

        // A session opened with the password alone, before two-factor was on, must not go on without a code (R1-56).
        $request->session()->regenerate();
        app(EndSessions::class)->forUser($user, except: $request->session()->getId());

        $request->session()->forget('two_factor.setup');
        $request->session()->put('two_factor.show_codes', true);

        return redirect()->route('two-factor.recovery-codes')->with('status', 'Two-factor sign-in is on. Your other sessions are signed out.');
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

    /**
     * True only in the session that started the waiting setup (R1-56). Another session, opened with the password alone, must
     * neither see the key nor confirm it: with the key it could sign in after the setup. It can only start again with a new key.
     */
    private function startedHere(Request $request, ?User $user = null): bool
    {
        $user ??= $request->user();
        $mark = $request->session()->get('two_factor.setup');

        return $user->two_factor_secret !== null && is_string($mark) && hash_equals(self::mark($user), $mark);
    }

    private function startAgain(User $user): RedirectResponse
    {
        return redirect()->route('two-factor.show')->with('status', $user->hasEnabledTwoFactorAuthentication()
            ? 'Two-factor sign-in is on.' : 'The setup did not start in this browser, or it was started again in another one. Please start again.');
    }

    /** Stands for one setup without giving its key away: the stored key is encrypted, and new for every start. */
    private static function mark(User $user): string
    {
        return hash('sha256', (string) $user->two_factor_secret);
    }
}
