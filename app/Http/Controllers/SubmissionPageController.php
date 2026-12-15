<?php

namespace App\Http\Controllers;

use App\Conference\AuthorStatus;
use App\Conference\SubmissionDraft;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionLink;
use App\Conference\SubmissionWindow;
use App\Mail\SubmissionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Providers\AppServiceProvider;
use App\Support\Input;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Throwable;

/**
 * The private link of a submission (R5-04, shared with R5-05 and R5-12): `/submissions/{token}`. The token is the only key. There is
 * no gate and no policy: a guest, a member, a team role and an admin all get exactly what the token gives, and nothing without it.
 * The page of a draft is the form, filled in; "Save the draft", "Preview and submit" and "Submit now" are POST on the same address
 * with a field `do`. A GET changes nothing (mail scanners open links).
 *
 * What a change here must not break:
 * - The token is never in a page, the session, a log, a cache key or a job. The forms have no `action` (they post to the address they
 *   came from), every answer is rendered and never redirected, nothing here uses `back()`, and the token parameters are marked
 *   `#[\SensitiveParameter]`. The session start and the headers are handled by route name and by path (see the middleware).
 * - Nothing but the `sub_` fields and `do` is read from a post. The address, the user, the conference, the status and the reference
 *   of the row are never changed through the link: a forwarded link can change the text, never the address (so never where the
 *   confirmation and the decision go). A member's draft keeps the stored name as well.
 * - The typed text is view data of one answer, never in the session. Every refusal (422, 419, 429, the deadline) shows it again.
 */
class SubmissionPageController extends Controller
{
    private const SUBMITTED_ALREADY = 'This abstract was submitted already. The changes were not saved.';

    public function show(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $submission = SubmissionLink::find($token);
        if ($submission === null) {
            return self::invalid();
        }
        $conference = $submission->conference;

        if (! $submission->isDraft()) {
            return self::render($submission, $conference, 'submitted', []);
        }
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, SubmissionForm::typedOf($submission), posted: false);
        }

        return self::render($submission, $conference, 'form', SubmissionForm::typedOf($submission), notice: 'Your draft is open again, as you left it.');
    }

    public function act(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $submission = SubmissionLink::find($token);
        if ($submission === null) {
            return self::invalid();
        }
        $conference = $submission->conference;
        // Only the word `do` and the `sub_` fields are read.
        $typed = self::posted($request, $submission);
        $do = Input::text($request->input('do'));

        if (! $submission->isDraft()) {
            // A stale tab: nothing is changed, and the author is told so.
            return self::render($submission, $conference, 'submitted', [], notice: self::SUBMITTED_ALREADY);
        }
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, $typed, posted: true);
        }

        return match ($do) {
            'draft' => $this->draft($submission, $conference, $typed),
            'preview' => $this->preview($submission, $conference, $typed),
            'submit' => $this->submit($submission, $conference, $typed, $token),
            default => self::render($submission, $conference, 'form', $typed),
        };
    }

    /** "Save the draft": lengths only; no e-mail, no new link, no limit counted. */
    private function draft(Submission $submission, Conference $conference, array $typed): Response
    {
        $member = $submission->user_id !== null;
        $validator = Validator::make($typed, SubmissionForm::draftRules($conference, $member, withEmail: false), SubmissionForm::draftMessages());
        if ($validator->fails()) {
            return self::render($submission, $conference, 'form', $typed, 422, $validator->errors());
        }

        $result = SubmissionDraft::save($submission, $typed);
        if ($result === 'gone') {
            return self::invalid();
        }
        if ($result === 'submitted') {
            return self::render($submission, $conference, 'submitted', [], notice: self::SUBMITTED_ALREADY);
        }

        $submission->refresh();

        return self::render($submission, $conference, 'form', SubmissionForm::typedOf($submission), notice: 'Your draft is saved.');
    }

    /** "Preview and submit": the full rules and the word limit; nothing is stored. */
    private function preview(Submission $submission, Conference $conference, array $typed): Response
    {
        $validator = SubmissionForm::validator($conference, $typed, $submission->user_id !== null, withEmail: false);
        if ($validator->fails()) {
            return self::render($submission, $conference, 'form', $typed, 422, $validator->errors());
        }

        return self::render($submission, $conference, 'preview', $typed);
    }

    /**
     * "Submit now": the full rules again, then one transaction (see SubmissionDraft::submit). The token stays: the draft's link is the
     * link of the submission page. The confirmation goes to the stored address, at once, after the answer. The personal limits are
     * not counted again: the save of the draft was counted, and a draft can be submitted once.
     */
    private function submit(Submission $submission, Conference $conference, array $typed, #[\SensitiveParameter] string $token): Response
    {
        $validator = SubmissionForm::validator($conference, $typed, $submission->user_id !== null, withEmail: false);
        if ($validator->fails()) {
            return self::render($submission, $conference, 'form', $typed, 422, $validator->errors());
        }

        $done = SubmissionDraft::submit($submission, $typed);
        if ($done['result'] === 'gone') {
            return self::invalid();
        }
        $row = $done['submission'];
        if ($row === null) {
            return self::invalid();
        }
        // A second click, or another tab: the reference of the first submit, and no second e-mail.
        $answer = self::render($row, $conference, 'done', $typed, done: self::doneCard($row));
        if ($done['result'] === 'already') {
            return $answer;
        }

        $name = (string) $conference->name;
        $reference = (string) $row->reference;
        $email = (string) $row->email;
        $link = SubmissionLink::url($token);
        $id = $row->id;
        defer(function () use ($email, $name, $reference, $link, $id) {
            try {
                Mail::to($email)->send(new SubmissionReceived($name, $reference, $link));
            } catch (Throwable $e) {
                Log::warning('A submission confirmation could not be sent.', ['submission' => $id, 'kind' => 'received', 'error' => $e::class]);
            }
        });

        return $answer;
    }

    /** The limiter's answer (see AppServiceProvider): a post on an open draft shows the form again with the text; all else is a plain 429. */
    public static function tooMany(Request $request, array $headers): Response
    {
        $submission = self::ofRoute($request);
        if ($submission === null || ! $request->isMethod('POST') || ! ConcernController::isSameSite($request)) {
            return response('Too Many Requests', 429);
        }
        $conference = $submission->conference;
        if (! $submission->isDraft()) {
            return response('Too Many Requests', 429);
        }

        $typed = self::posted($request, $submission);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, $typed, posted: true, status: 429);
        }

        return self::render($submission, $conference, 'form', $typed, 429, new MessageBag(['notice' => [AppServiceProvider::tooMany($headers).' Your text is still here.']]));
    }

    /**
     * The session ran out while the form was open (419, see bootstrap/app.php): the text is shown again with a fresh token.
     * An unknown token gives the 404 page; a submission that is not a draft any more gives the plain 419 page.
     */
    public static function expired(Request $request): ?Response
    {
        $submission = self::ofRoute($request);
        if ($submission === null) {
            return self::invalid();
        }
        if (! $submission->isDraft()) {
            return null;
        }
        $conference = $submission->conference;
        $typed = self::posted($request, $submission);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, $typed, posted: true, status: 419);
        }

        return self::render($submission, $conference, 'form', $typed, 419, new MessageBag(['notice' => ['The page was open for a long time. Your text is still here: please send it again.']]));
    }

    /** The submission of the route's token (the limiter and the 419 answer run before the controller). */
    private static function ofRoute(Request $request): ?Submission
    {
        $token = $request->route('token');

        return is_string($token) ? SubmissionLink::find($token) : null;
    }

    /**
     * What was posted, and nothing else: the `sub_` fields as plain strings, the address always the stored one (a posted address is
     * ignored), and for a member's draft the stored name as well.
     *
     * @return array<string, mixed>
     */
    private static function posted(Request $request, Submission $submission): array
    {
        $typed = SubmissionForm::typed($request, null);
        $typed['sub_email'] = (string) $submission->email;
        if ($submission->user_id !== null) {
            $typed['sub_name'] = (string) $submission->author_name;
        }

        return $typed;
    }

    /**
     * After the deadline: the notice and the text read-only, only when something was typed. A post says that nothing was stored.
     *
     * @param  array<string, mixed>  $typed
     */
    private static function closed(Submission $submission, Conference $conference, array $typed, bool $posted, int $status = 200): Response
    {
        $any = trim((string) $typed['sub_title']) !== '' || SubmissionForm::wordCount($typed) > 0;

        return self::render($submission, $conference, 'closed', $typed, $status, showText: $any, posted: $posted);
    }

    /** @return array{title: string, format: string, strand: string, reference: ?string, email: string} */
    private static function doneCard(Submission $row): array
    {
        return [
            'title' => (string) $row->title,
            'format' => SubmissionWindow::FORMATS[(string) $row->format] ?? '',
            'strand' => (string) $row->strand,
            'reference' => $row->reference,
            'email' => (string) $row->email,
        ];
    }

    /** The 404 page of a link that does not work: the same for an unknown, a renewed and a deleted token. */
    private static function invalid(): Response
    {
        return response()->view('submissions.invalid', ['team' => (string) config('ern.conference_email')], 404)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * One answer: the page without the session. The errors and the typed text are view data of this one answer.
     *
     * @param  array<string, mixed>  $typed
     * @param  array<string, mixed>|null  $done
     */
    private static function render(Submission $submission, Conference $conference, string $state, array $typed, int $status = 200, ?MessageBag $errors = null, ?string $notice = null, ?array $done = null, bool $showText = false, bool $posted = false): Response
    {
        view()->share('errors', (new ViewErrorBag)->put('default', self::onePerGroup($errors ?? new MessageBag)));

        $limit = (int) $conference->submission_word_limit;
        $window = $conference->submissionWindow();
        $draft = $submission->isDraft();
        $words = $typed === [] ? 0 : SubmissionForm::wordCount($typed);
        $abstract = $typed !== [] && (in_array($state, ['preview'], true) || $showText) ? SubmissionForm::shown($typed, $limit) : null;

        // The page of a submitted abstract (R5-05): only the state the author may see, from `status`. No review and no reviewer is
        // loaded here. `feedback` (R5-11) is the text of the newest SENT decision (highest round with `sent_at`): never a saved,
        // unsent one. The view shows it only for the states that follow a decision.
        $submitted = $state === 'submitted';
        $authorStatus = $submitted ? AuthorStatus::of($submission) : null;
        $feedback = null;
        if ($submitted && in_array($authorStatus, [AuthorStatus::REVISE, AuthorStatus::REJECTED, AuthorStatus::ACCEPTED], true)) {
            $feedback = SubmissionDecision::query()->where('submission_id', $submission->id)->whereNotNull('sent_at')
                ->orderByDesc('round')->value('feedback');
        }

        return response()->view('submissions.page', [
            'authorStatus' => $authorStatus,
            'feedback' => $feedback,
            'registerLink' => $authorStatus === AuthorStatus::ACCEPTED && $conference->status === Conference::UPCOMING && $conference->hasRegistration(),
            'submission' => $submission,
            'conference' => $conference,
            'window' => $window,
            'state' => $state,
            'typed' => $typed,
            'member' => null,
            'contact' => $submission->user_id !== null ? 'account' : 'stored',
            'skip' => $submission->user_id !== null ? ['sub_name', 'sub_email'] : ['sub_email'],
            'strands' => SubmissionForm::strands($conference),
            'days' => SubmissionForm::days($conference),
            'limit' => $limit,
            'words' => $words,
            'abstract' => $abstract,
            'done' => $done,
            'notice' => $notice,
            'posted' => $posted,
            'savedLine' => $draft && $submission->draft_saved_at !== null ? 'Draft, last saved at '.$window->momentText($submission->draft_saved_at, withDate: true).'.' : null,
        ], $status)->header('Cache-Control', 'no-store, private');
    }

    /** A refused day box ("sub_days.2") is the message of the whole list, which the page marks once. */
    private static function onePerGroup(MessageBag $errors): MessageBag
    {
        $grouped = [];
        foreach ($errors->messages() as $key => $messages) {
            $key = str_starts_with($key, 'sub_days.') ? 'sub_days' : $key;
            $grouped[$key] ??= $messages;
        }

        return new MessageBag($grouped);
    }
}
