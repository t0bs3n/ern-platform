<?php

namespace App\Http\Controllers\Admin;

use App\Conference\FinalDecision;
use App\Conference\FinalDecisionException;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DecisionRequest;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The final decision of a submission (R5-10): save it, take over the reviewer comments, change it, hand it to an admin and back.
 * The routes carry `can:decide-submissions` and the policies of App\Policies\SubmissionPolicy (`decide`, `declareEditorConflict`,
 * `clearEditorConflict`: never the person's own submission, never a draft). The work and the content log lines are in
 * App\Conference\FinalDecision. Saving sends nothing and changes no status: sending is R5-11.
 */
class SubmissionDecisionController extends Controller
{
    public function __construct(private readonly FinalDecision $decisions) {}

    /** `do=save` saves; `do=take` only fills the form again with the reviewer comments below the typed text. Nothing is stored for a take. */
    public function update(DecisionRequest $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $data = $request->validated();
        $typed = ['result' => (string) ($data['result'] ?? ''), 'feedback' => (string) ($data['feedback'] ?? '')];

        if ($data['do'] === 'take') {
            return $this->take($submission, $this->back($conference, $submission), $typed);
        }

        try {
            $this->decisions->save($submission, $request->user(), $typed['result'], $data['feedback'] ?? null);
        } catch (FinalDecisionException $refusal) {
            return $this->refused($refusal, $this->back($conference, $submission)->withInput($typed));
        }

        return $this->back($conference, $submission)->with('status', 'Decision saved. It is not sent yet.');
    }

    /** "Change the decision": the unsent decision is deleted and the form shows what it held. */
    public function destroy(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $back = $this->back($conference, $submission);
        try {
            $held = $this->decisions->remove($submission, $request->user(), Input::number($request->input('decision')), Input::number($request->input('knows')));
        } catch (FinalDecisionException $refusal) {
            return $this->refused($refusal, $back);
        }

        return $back->withInput(['result' => $held['result'], 'feedback' => (string) $held['feedback']])
            ->with('status', 'The decision is removed. You can change it now.'.($held['arrived'] ? ' An e-mail with the old decision may have reached the author. Ask the author before you send a new one.' : ''));
    }

    public function declareConflict(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $back = $this->back($conference, $submission);
        try {
            $this->decisions->declareConflict($submission, $request->user());
        } catch (FinalDecisionException $refusal) {
            return $this->refused($refusal, $back);
        }

        // The list, not the submission: this person no longer sees it (R5-43).
        return redirect()->route('admin.conference.submissions.index', $conference)->with('status', 'An admin decides this submission now. You no longer see it.');
    }

    public function clearConflict(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $back = $this->back($conference, $submission);
        try {
            $this->decisions->clearConflict($submission, $request->user());
        } catch (FinalDecisionException $refusal) {
            return $this->refused($refusal, $back);
        }

        // Who handed back a review of it because of a conflict stays out (R5-45).
        $free = User::query()->whereRelation('roles', 'role', Role::FinalEditor->value)->whereNull('membership_ended_at')
            ->whereNotIn('id', DB::table('submission_editor_conflicts')->where('submission_id', $submission->id)->select('user_id'))->exists();

        return $back->with('status', $free ? 'The final editor can decide again.'
            : 'The final editor handed back a review of this submission because of a conflict, so an admin or another final editor decides.');
    }

    /**
     * The session ran out while the form was open (419, see bootstrap/app.php): a page of its own with only the feedback that was
     * posted, to copy. No abstract, no title and no lookup of the row, so that a post that cannot be trusted learns nothing. The
     * caller has checked that the post comes from the site itself.
     */
    public static function expired(Request $request): Response
    {
        return response()->view('admin.conference.submissions.decision-expired', ['feedback' => Input::text($request->input('feedback'))], 419);
    }

    /**
     * The sign-in ran out while the form was open (R5-40): the same page with the posted text read-only, built from the post alone.
     * Nothing is looked up, kept or logged. The caller has checked that the post comes from the site itself.
     */
    public static function signedOut(Request $request): Response
    {
        return response()->view('admin.conference.submissions.decision-expired', ['feedback' => Input::text($request->input('feedback')), 'signedOut' => true], 419)->header('Cache-Control', 'no-store, private');
    }

    /** @param  array{result: string, feedback: string}  $typed */
    private function take(Submission $submission, RedirectResponse $back, array $typed): RedirectResponse
    {
        $round = FinalDecision::currentRound($submission);
        if ($round === null) {
            return $back->withErrors(['decision' => FinalDecision::NOTHING_LEFT])->withInput($typed);
        }
        if ($submission->decisions()->where('round', $round)->exists()) {
            return $back->withErrors(['decision' => FinalDecision::ALREADY_SAVED])->withInput($typed);
        }

        $text = FinalDecision::takeOver($submission->reviews()->orderBy('assigned_at')->orderBy('id')->get(), $typed['feedback']);
        if ($text === null) {
            return $back->withErrors(['feedback' => 'There is no review yet.'])->withInput($typed);
        }
        $back->withInput(['result' => $typed['result'], 'feedback' => $text]);
        if (mb_strlen($text) > FinalDecision::MAX_FEEDBACK) {
            $back->withErrors(['feedback' => 'The feedback is now longer than 4,000 characters. Shorten it before you save.']);
        }

        return $back;
    }

    private function refused(FinalDecisionException $refusal, RedirectResponse $back): RedirectResponse
    {
        if ($refusal->abort !== null) {
            abort($refusal->abort);
        }

        return $back->withErrors(['decision' => $refusal->getMessage()]);
    }

    private function back(Conference $conference, Submission $submission): RedirectResponse
    {
        return redirect()->to(route('admin.conference.submissions.show', [$conference, $submission]).'#decision');
    }
}
