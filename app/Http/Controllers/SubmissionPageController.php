<?php

namespace App\Http\Controllers;

use App\Conference\AuthorStatus;
use App\Conference\SubmissionDraft;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionLink;
use App\Conference\SubmissionRevision;
use App\Conference\SubmissionWindow;
use App\Mail\RevisionReceived;
use App\Mail\SubmissionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Providers\AppServiceProvider;
use App\Support\Input;
use App\Teaching\WithdrawalRecord;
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
 *
 * R5-39: a draft takes two more words of `do`: `delete` (the confirmation page, nothing changes) and `delete-now` (SubmissionDraft::delete, then the
 * record line for a restore, no e-mail). Both work before and after the deadline. A row that is not a draft is never deleted here.
 *
 * R5-38: the 404 page of a post from the site itself shows the posted text read-only (see invalid()).
 *
 * R5-12: a `revising` row takes four more words of `do`: `revise` (the form, filled from the row), `revision-edit`, `revision-preview`
 * and `revision-submit`. The name and the address of a revision are always the stored ones, whoever is signed in. See SubmissionRevision.
 */
class SubmissionPageController extends Controller
{
    private const SUBMITTED_ALREADY = 'This abstract was submitted already. The changes were not saved.';

    private const REVISED_ALREADY = 'Your revision was received already. Nothing was changed.';

    private const CANNOT_REVISE = 'This abstract cannot be revised. Nothing was changed.';

    private const DRAFT_WORDS = ['draft', 'preview', 'submit', 'edit', 'delete', 'delete-now'];

    private const REVISION_WORDS = ['revise', 'revision-edit', 'revision-preview', 'revision-submit'];

    public function show(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $submission = SubmissionLink::find($token);
        if ($submission === null) {
            return self::invalid();
        }

        return $this->page($submission);
    }

    public function act(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $submission = SubmissionLink::find($token);
        if ($submission === null) {
            return self::invalid($request);
        }

        return $this->perform($request, $submission, $token);
    }

    /**
     * R5-16: the same page for a signed-in member, at `/submissions/mine/{id}`. The row is found only through the account's own
     * `user_id` (never through the address): an unknown id, another member's row, a guest's row with the member's address and a row
     * deleted meanwhile all answer the same 404. The gate `use-member-area` runs in the route.
     */
    public function showMine(Request $request, int $id): Response
    {
        return $this->page(self::ownedBy($request, $id) ?? abort(404));
    }

    public function actMine(Request $request, int $id): Response
    {
        return $this->perform($request, self::ownedBy($request, $id) ?? abort(404), null);
    }

    private static function ownedBy(Request $request, int $id): ?Submission
    {
        $user = $request->user();

        // The 419 answer runs before the route's gate, so the gate is checked here as well.
        return $user !== null && $user->can('use-member-area') ? $user->submissions()->whereKey($id)->first() : null;
    }

    /** Whether this answer is for the member page (by the route's name: the shared code needs no flag passed around). */
    private static function mine(): bool
    {
        return request()->routeIs('submissions.mine', 'submissions.mine.act');
    }

    /** A row that was deleted under the lock: the 404 page of a dead link, or on the member page the plain 404. */
    private static function gone(): Response
    {
        return self::mine() ? abort(404) : self::invalid();
    }

    private function page(Submission $submission): Response
    {
        $conference = $submission->conference;

        if (! $submission->isDraft()) {
            return self::render($submission, $conference, 'submitted', []);
        }
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, SubmissionForm::typedOf($submission), posted: false);
        }

        return self::render($submission, $conference, 'form', SubmissionForm::typedOf($submission), notice: 'Your draft is open again, as you left it.');
    }

    /** $token is the private link's token, or null on the member page (no token exists there). */
    private function perform(Request $request, Submission $submission, #[\SensitiveParameter] ?string $token): Response
    {
        $conference = $submission->conference;
        // Only the word `do` and the `sub_` fields are read.
        $do = Input::text($request->input('do'));

        if (! $submission->isDraft()) {
            return $this->afterSubmit($request, $submission, $conference, $do);
        }
        $typed = self::posted($request, $submission);
        // R5-39: a draft can be deleted before and after the deadline.
        if ($do === 'delete') {
            return self::render($submission, $conference, 'delete', $typed);
        }
        if ($do === 'delete-now') {
            return $this->deleteDraft($submission, $conference);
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

    /**
     * A post to a row that is not a draft. Only a `revising` row takes the revision words, and only until its due day; every other
     * case changes nothing and says so (the table is in docs/briefs/R5-12.md).
     */
    private function afterSubmit(Request $request, Submission $submission, Conference $conference, string $do): Response
    {
        $revisionWord = in_array($do, self::REVISION_WORDS, true);
        $status = (string) $submission->status;

        if ($status === Submission::REVISING && $revisionWord) {
            if (! SubmissionRevision::isOpen($submission)) {
                // Nothing was typed by the button `revise`: only the notice. A post with text shows it to copy.
                return self::revisionClosed($submission, $conference, $do === 'revise' ? SubmissionForm::typed(null) : self::revisionTyped($request, $submission, $do), posted: true);
            }
            $typed = self::revisionTyped($request, $submission, $do);

            return match ($do) {
                'revise', 'revision-edit' => self::render($submission, $conference, 'revise', $typed),
                'revision-preview' => $this->revisionPreview($submission, $conference, $typed),
                default => $this->revisionSubmit($submission, $conference, $typed),
            };
        }
        if ($status === Submission::REVISED) {
            if ($do === 'revision-submit') {
                return self::alreadyRevised($submission, $conference, self::revisionTyped($request, $submission, $do));
            }

            return self::render($submission, $conference, 'submitted', [], notice: self::REVISED_ALREADY);
        }

        // A stale tab: nothing is changed, and the author is told so.
        return self::render($submission, $conference, 'submitted', [], notice: $revisionWord && $status !== Submission::REVISING ? self::CANNOT_REVISE : self::SUBMITTED_ALREADY);
    }

    /** "Preview the revision": the full rules and the word limit; nothing is stored. */
    private function revisionPreview(Submission $submission, Conference $conference, array $typed): Response
    {
        $validator = SubmissionForm::validator($conference, $typed, true, withEmail: false, storedStrand: $submission->strand);
        if ($validator->fails()) {
            return self::render($submission, $conference, 'revise', $typed, 422, $validator->errors());
        }

        return self::render($submission, $conference, 'revise-preview', $typed);
    }

    /**
     * "Submit the revision": the full rules again, then one transaction (see SubmissionRevision::submit). The confirmation goes to the
     * stored address only, at once, after the answer, and only for the one revision that was stored: a second click gets the card again.
     */
    private function revisionSubmit(Submission $submission, Conference $conference, array $typed): Response
    {
        $validator = SubmissionForm::validator($conference, $typed, true, withEmail: false, storedStrand: $submission->strand);
        if ($validator->fails()) {
            return self::render($submission, $conference, 'revise', $typed, 422, $validator->errors());
        }

        $done = SubmissionRevision::submit($submission, $typed);
        if ($done['result'] === 'gone' || $done['submission'] === null) {
            return self::gone();
        }
        $row = $done['submission'];
        if ($done['result'] === 'closed') {
            // The date passed while the author typed, or the row changed: nothing was stored, the text is shown to copy.
            return $row->status === Submission::REVISING
                ? self::revisionClosed($row, $conference, $typed, posted: true)
                : self::render($row, $conference, 'submitted', [], notice: self::CANNOT_REVISE);
        }
        if ($done['result'] === 'already') {
            return self::alreadyRevised($row, $conference, $typed);
        }
        $answer = self::render($row, $conference, 'revise-done', $typed, done: self::doneCard($row));

        $name = (string) $conference->name;
        $reference = (string) $row->reference;
        $email = (string) $row->email;
        $id = $row->id;
        defer(function () use ($email, $name, $reference, $id) {
            try {
                Mail::to($email)->send(new RevisionReceived($name, $reference));
            } catch (Throwable $e) {
                Log::warning('A revision confirmation could not be sent.', ['submission' => $id, 'kind' => 'revision', 'error' => $e::class]);
            }
        });

        return $answer;
    }

    /**
     * "Submit the revision" on a row that is revised already. The same text (a double click) gets the card again and no second e-mail;
     * other text (a second tab) is not stored, and is shown read-only with the sentence that the revision was received already.
     *
     * @param  array<string, mixed>  $typed
     */
    private static function alreadyRevised(Submission $row, Conference $conference, array $typed): Response
    {
        if (self::sameText($typed, SubmissionForm::typedOf($row))) {
            return self::render($row, $conference, 'revise-done', $typed, done: self::doneCard($row));
        }

        return self::render($row, $conference, 'revise-received', $typed, notice: self::REVISED_ALREADY, showText: true, posted: true);
    }

    /** Whether two typed texts are the same once stored: the text fields as writeText keeps them; the two boxes are ignored. */
    private static function sameText(array $a, array $b): bool
    {
        $norm = function (array $typed): array {
            $out = [];
            foreach (SubmissionForm::textFields() as $field) {
                $value = (string) ($typed[$field] ?? '');
                $out[$field] = match ($field) {
                    'sub_coauthors', 'sub_references' => implode("\n", SubmissionForm::lines($value)),
                    'sub_keywords' => implode(', ', SubmissionForm::keywordPieces($value)),
                    default => trim($value),
                };
            }
            $days = array_values(array_unique((array) ($typed['sub_days'] ?? [])));
            sort($days);
            $out['sub_days'] = $days;

            return $out;
        };

        return $norm($a) === $norm($b);
    }

    /**
     * The values of a revision form: the row's own for `revise`, else what was posted. The name and the address are the stored ones,
     * for a guest and a member alike: a posted `sub_name` or `sub_email` is ignored.
     *
     * @return array<string, mixed>
     */
    private static function revisionTyped(Request $request, Submission $submission, string $do): array
    {
        if ($do === 'revise') {
            return SubmissionForm::typedOf($submission);
        }
        $typed = SubmissionForm::typed($request, null);
        $typed['sub_email'] = (string) $submission->email;
        $typed['sub_name'] = (string) $submission->author_name;

        return $typed;
    }

    /**
     * After the due day: the notice, and the text read-only when something was typed. Nothing is stored.
     *
     * @param  array<string, mixed>  $typed
     */
    private static function revisionClosed(Submission $submission, Conference $conference, array $typed, bool $posted, int $status = 200): Response
    {
        $any = trim((string) $typed['sub_title']) !== '' || SubmissionForm::wordCount($typed) > 0;

        return self::render($submission, $conference, 'revise-closed', $typed, $status, showText: $any, posted: $posted);
    }

    /** A 419 or 429 on a `revising` row with a revision word: the text is shown again. Null for anything else. */
    private static function revisionRefusal(Request $request, Submission $submission, int $status, string $notice): ?Response
    {
        $do = Input::text($request->input('do'));
        if ($submission->status !== Submission::REVISING || ! in_array($do, self::REVISION_WORDS, true)) {
            return null;
        }
        $conference = $submission->conference;
        if (! SubmissionRevision::isOpen($submission)) {
            return self::revisionClosed($submission, $conference, $do === 'revise' ? SubmissionForm::typed(null) : self::revisionTyped($request, $submission, $do), posted: true, status: $status);
        }

        return self::render($submission, $conference, 'revise', self::revisionTyped($request, $submission, $do), $status, new MessageBag(['notice' => [$notice]]));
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
            return self::gone();
        }
        if ($result === 'submitted') {
            return self::render($submission, $conference, 'submitted', [], notice: self::SUBMITTED_ALREADY);
        }

        // Another tab can have sent or deleted it since (R1-86).
        $submission = $submission->fresh();
        if ($submission === null) {
            return self::gone();
        }
        if ($submission->status !== Submission::DRAFT) {
            return self::render($submission, $conference, 'submitted', [], notice: self::SUBMITTED_ALREADY);
        }

        return self::render($submission, $conference, 'form', SubmissionForm::typedOf($submission), notice: 'Your draft is saved.');
    }

    /**
     * "Delete this draft" (R5-39), second step: the row is locked and checked again (see SubmissionDraft::delete). No e-mail. The
     * record line for a restore is written after the commit. A row that is not a draft any more stays and gets the usual notice.
     */
    private function deleteDraft(Submission $submission, Conference $conference): Response
    {
        $done = SubmissionDraft::delete($submission);
        if ($done['result'] === 'gone') {
            return self::gone();
        }
        if ($done['result'] === 'submitted') {
            $row = $submission->fresh() ?? $submission;

            return self::render($row, $conference, 'submitted', [], notice: self::SUBMITTED_ALREADY);
        }
        WithdrawalRecord::appendSubmissionSafely([[$submission->id, $done['created']]]);

        return self::render($submission, $conference, 'deleted', []);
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
    private function submit(Submission $submission, Conference $conference, array $typed, #[\SensitiveParameter] ?string $token): Response
    {
        $validator = SubmissionForm::validator($conference, $typed, $submission->user_id !== null, withEmail: false);
        if ($validator->fails()) {
            return self::render($submission, $conference, 'form', $typed, 422, $validator->errors());
        }

        $done = SubmissionDraft::submit($submission, $typed);
        if ($done['result'] === 'gone') {
            return self::gone();
        }
        $row = $done['submission'];
        if ($row === null) {
            return self::gone();
        }
        // A second click, or another tab: the reference of the first submit, and no second e-mail.
        $answer = self::render($row, $conference, 'done', $typed, done: self::doneCard($row));
        if ($done['result'] === 'already') {
            return $answer;
        }

        $name = (string) $conference->name;
        $reference = (string) $row->reference;
        $email = (string) $row->email;
        $id = $row->id;
        // R5-16 (decided by Tobi): from the member page no private link exists to put into the e-mail, and a new one would stop the
        // draft's. The e-mail holds the address of the member page instead, and no new link is made.
        $link = $token === null ? route('submissions.mine', $id) : SubmissionLink::url($token);
        $mail = new SubmissionReceived($name, $reference, $link);
        if ($token === null) {
            $mail->forMemberPage();
        }
        defer(function () use ($email, $mail, $id) {
            try {
                Mail::to($email)->send($mail);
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
            return self::revisionRefusal($request, $submission, 429, AppServiceProvider::tooMany($headers).' Your text is still here.') ?? response('Too Many Requests', 429);
        }

        $typed = self::posted($request, $submission);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, $typed, posted: true, status: 429);
        }

        return self::render($submission, $conference, 'form', $typed, 429, new MessageBag(['notice' => [AppServiceProvider::tooMany($headers).' Your text is still here.']]));
    }

    /**
     * The session ran out while the form was open (419, see bootstrap/app.php): the text is shown again with a fresh token.
     * An unknown token gives the 404 page; a submission that is not a draft gives the plain 419 page, except a `revising` one with a revision word (R5-12): its text is shown again.
     */
    public static function expired(Request $request): ?Response
    {
        $submission = self::ofRoute($request);
        if ($submission === null) {
            return self::invalid($request);
        }
        if (! $submission->isDraft()) {
            return self::revisionRefusal($request, $submission, 419, 'The page was open for a long time. Your text is still here: please send it again.');
        }
        $conference = $submission->conference;
        $typed = self::posted($request, $submission);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($submission, $conference, $typed, posted: true, status: 419);
        }

        return self::render($submission, $conference, 'form', $typed, 419, new MessageBag(['notice' => ['The page was open for a long time. Your text is still here: please send it again.']]));
    }

    /**
     * The 419 of the member page (R5-16). A member who is still signed in and owns the row gets what expired() gives. Everyone else
     * (the usual case: the session ran out, there is no "remember me" on this site) gets the page "signed out" with the posted text
     * read-only, built from the post alone: nothing is looked up by the id, nothing stored is shown, nothing is kept.
     */
    public static function expiredMine(Request $request): ?Response
    {
        if (self::ofRoute($request) !== null) {
            return self::expired($request);
        }
        $abstract = null;
        $typed = SubmissionForm::typed($request, null);
        if (trim($typed['sub_title']) !== '' || SubmissionForm::wordCount($typed) > 0) {
            $abstract = SubmissionForm::shown($typed, null);
        }

        return response()->view('submissions.signed-out', ['abstract' => $abstract], 419)->header('Cache-Control', 'no-store, private');
    }

    /** The submission of the route's token (the limiter and the 419 answer run before the controller). */
    private static function ofRoute(Request $request): ?Submission
    {
        if (self::mine()) {
            $id = $request->route('id');

            return is_string($id) && ctype_digit($id) ? self::ownedBy($request, (int) $id) : null;
        }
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

    /**
     * The 404 page of a link that does not work: the same for an unknown, a renewed and a deleted token. R5-38: after a post from the
     * site itself with one of the words of the draft form or the revision form, the page also shows the posted text read-only, so that
     * an author whose link was renewed in another tab can copy it. The text comes from the post alone: nothing is looked up by the token
     * here, and nothing is stored or logged. Given a request without those marks (a GET, a post from another site, another word, an
     * empty post) it is the plain page.
     */
    private static function invalid(?Request $request = null): Response
    {
        $abstract = null;
        if ($request !== null && $request->isMethod('POST') && ConcernController::isSameSite($request)
            && in_array(Input::text($request->input('do')), [...self::DRAFT_WORDS, ...self::REVISION_WORDS], true)) {
            $typed = SubmissionForm::typed($request, null);
            if (trim($typed['sub_title']) !== '' || SubmissionForm::wordCount($typed) > 0) {
                // No conference is known here, so no word limit is shown.
                $abstract = SubmissionForm::shown($typed, null);
            }
        }

        return response()->view('submissions.invalid', ['team' => (string) config('ern.conference_email'), 'abstract' => $abstract], 404)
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
        $abstract = $typed !== [] && (in_array($state, ['preview', 'revise-preview'], true) || $showText) ? SubmissionForm::shown($typed, $limit) : null;
        $revision = str_starts_with($state, 'revise');
        // The due day of a revision (R5-12): the later of the date the author was told and the conference's. Only for a waiting row.
        $waiting = $submission->status === Submission::REVISING;
        $revisionDue = $waiting ? SubmissionRevision::dueOn($submission) : null;
        $revisionOpen = $waiting && SubmissionRevision::isOpen($submission);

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
            'mine' => self::mine(),
            'revision' => $revision,
            'revisionDue' => $revisionDue,
            'revisionOpen' => $revisionOpen,
            'contact' => $revision ? 'revision' : ($submission->user_id !== null ? 'account' : 'stored'),
            'skip' => $revision || $submission->user_id !== null ? ['sub_name', 'sub_email'] : ['sub_email'],
            'strands' => SubmissionForm::strands($conference, $revision ? $submission->strand : null),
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
