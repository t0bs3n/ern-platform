<?php

namespace App\Http\Controllers;

use App\Conference\SubmissionLinkResender;
use App\Support\OneAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Send me my link again" for submissions (R5-06), a copy of MyLecturesResendController. Open to everyone. The answer is the
 * same for a known address, an unknown address and a robot, and nothing is looked up before it: the lookup, the new links and
 * the e-mail run after the answer (SubmissionLinkResender). The address typed is never put into the session or the log. Always
 * redirects to a fixed address, never back(): the form also sits on pages whose address holds a token.
 */
class SubmissionLinkController extends Controller
{
    public function show(): View
    {
        return view('submissions.link');
    }

    public function store(Request $request): RedirectResponse
    {
        $page = redirect('/submissions/link');

        // A robot: any value in the hidden field, also a list. The same answer, nothing else.
        if (! filled($request->input('website'))) {
            $validator = OneAddress::check($request);
            if ($validator->fails()) {
                // No withInput(): the address is not put into the session.
                return $page->withErrors($validator);
            }

            $email = OneAddress::from($validator);
            defer(fn () => SubmissionLinkResender::send($email));
        }

        return $page->with('status', 'If we have a submission from this address, we sent you the link.');
    }
}
