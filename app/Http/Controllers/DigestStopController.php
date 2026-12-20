<?php

namespace App\Http\Controllers;

use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use Illuminate\Http\Response;

/**
 * The one-click stop link of the saved-search e-mail (R6-07). The token in the address is the only key: no sign-in, no gate, no session,
 * and the controller never asks who is signed in (nobody is: the route has no session). It can only switch e-mails off. Nothing is
 * logged, flashed or redirected, and no page names a member, an address, a search or a number. Every failure is the same page.
 */
class DigestStopController extends Controller
{
    /** The page with the button. Changes nothing, so that a link checker of a mail program cannot stop the e-mails. */
    public function show(#[\SensitiveParameter] string $token): Response
    {
        if (DigestStopLink::find($token) === null) {
            return $this->invalid();
        }

        return response()->view('saved.stop');
    }

    /** The stop. The body is never read: a mail program sends `List-Unsubscribe=One-Click`, the button sends nothing. A second one gives the same page. */
    public function stop(#[\SensitiveParameter] string $token, SavedSearches $searches): Response
    {
        $user = DigestStopLink::find($token);
        if ($user === null || $searches->stopAll($user) === null) {
            return $this->invalid();
        }

        return response()->view('saved.stopped');
    }

    private function invalid(): Response
    {
        return response()->view('saved.stop-invalid', [], 404);
    }
}
