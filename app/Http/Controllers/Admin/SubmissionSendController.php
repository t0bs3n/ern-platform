<?php

namespace App\Http\Controllers\Admin;

use App\Conference\DecisionSender;
use App\Conference\DecisionSendFailed;
use App\Conference\FinalDecisionException;
use App\Http\Controllers\Controller;
use App\Members\MailingSender;
use App\Models\Conference;
use App\Models\Submission;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Sending decisions to the authors (R5-11): "Send to the author" for one submission, and "Send all saved decisions" (the
 * confirmation page and the marking). The routes carry `can:decide-submissions` and, for one submission, `can:decide,submission`;
 * the role, the own submission and the conflict are checked again inside the lock (App\Conference\DecisionSender). The only
 * input of the first is the id of the decision the page showed (R5-42); "Send all" reads none. The work is in DecisionSender; the e-mails of "Send all" go out through the job.
 */
class SubmissionSendController extends Controller
{
    public const SWITCHED_OFF = 'Sending is switched off: the mail settings are not complete.';

    public const NONE_WAITING = 'There is no saved decision waiting to be sent.';

    public function __construct(private readonly DecisionSender $sender) {}

    public function send(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $back = redirect()->to(route('admin.conference.submissions.show', [$conference, $submission]).'#decision');
        try {
            $done = $this->sender->send($submission, $request->user(), Input::number($request->input('decision')), Input::number($request->input('knows')));
        } catch (FinalDecisionException $refusal) {
            if ($refusal->abort !== null) {
                abort($refusal->abort);
            }

            return $back->withErrors(['decision' => $refusal->getMessage()]);
        } catch (DecisionSendFailed $failed) {
            return $back->withErrors(['decision' => $failed->getMessage()]);
        }

        return $back->with('status', $done === 'sent' ? 'Sent to the corresponding author.' : DecisionSender::ALREADY_SENT);
    }

    /** The confirmation page with the count. Changes nothing. */
    public function confirmAll(Request $request, Conference $conference): View
    {
        $counts = DecisionSender::counts($conference, $request->user());

        return view('admin.conference.submissions.send-all', [
            'conference' => $conference,
            'saved' => $counts['saved'],
            'datePassed' => $counts['datePassed'],
            'unclear' => count($counts['unclear']) + $counts['unclearMore'],
            'enabled' => MailingSender::enabled(),
        ]);
    }

    public function sendAll(Request $request, Conference $conference): RedirectResponse
    {
        $back = redirect()->to(route('admin.conference.submissions.index', $conference));
        if (! MailingSender::enabled()) {
            return $back->with('status', self::SWITCHED_OFF);
        }

        try {
            $marked = $this->sender->markAll($conference, $request->user());
        } catch (FinalDecisionException $refusal) {
            abort($refusal->abort ?? 403);
        }

        if ($marked > 0 && DecisionSender::isPaused()) {
            return $back->with('status', 'Saved for sending: '.$marked.' '.($marked === 1 ? 'decision' : 'decisions').'. Sending is paused, because the mail server did not confirm the last e-mails. It tries again within an hour.');
        }

        return $back->with('status', $marked === 0
            ? self::NONE_WAITING
            : 'Sending '.$marked.' '.($marked === 1 ? 'decision' : 'decisions').'. This takes a few minutes. This page shows how far it has got.');
    }
}
