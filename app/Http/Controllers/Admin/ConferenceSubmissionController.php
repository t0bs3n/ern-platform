<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AbstractExportCsv;
use App\Conference\AbstractFromSubmission;
use App\Conference\DecisionSender;
use App\Conference\FinalDecision;
use App\Conference\ReviewerAssignment;
use App\Conference\ReviewStatus;
use App\Conference\SubmissionConflicts;
use App\Conference\SubmissionContact;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionRevision;
use App\Database\Citation;
use App\Http\Controllers\Controller;
use App\Mail\SubmissionDecided;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The submissions of a conference on the Conference tab (R5-07), read only, for the conference team, the final editor and
 * admins (the gate `see-submissions` on the routes). A person's own submission is never shown to them: the list shows the number
 * and "Your own submission" and nothing else, and the page answers 403 (App\Policies\SubmissionPolicy). Reading writes nothing.
 * The e-mail address is not read into the list and cannot be searched. On the page of one submission it is read only for a person
 * who may change it (the conference team and admins, R5-13), and only into the contact form.
 */
class ConferenceSubmissionController extends Controller
{
    public const SEARCH_MAX = 200;

    public function index(Request $request, Conference $conference): View
    {
        $user = $request->user();
        // select() before withCount(): the counts are added to the columns named here. The reviewer of an open row must still be able
        // to review (a member who left or lost the role leaves a free place, which counts as open for nobody).
        $rows = $conference->submissions()->where('status', '!=', Submission::DRAFT)
            ->select(['id', 'conference_id', 'reference', 'title', 'author_name', 'strand', 'format', 'status', 'submitted_at', 'editor_conflict'])
            ->with('decisions:id,submission_id,round,result,sent_at,send_requested_at')
            ->withCount([
                'reviews as open_reviews_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::OPEN)
                    ->whereHas('reviewer', fn ($reviewer) => SubmissionConflicts::reviewers($reviewer)),
                'reviews as done_reviews_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::DONE),
            ])
            ->get()
            ->sort(fn (Submission $a, Submission $b) => strnatcmp((string) $a->reference, (string) $b->reference))
            ->values();
        $drafts = $conference->submissions()->where('status', Submission::DRAFT)->count();

        $status = $request->query('status');
        $status = is_string($status) && array_key_exists($status, ReviewStatus::LABELS) ? $status : null;
        $search = $request->query('q');
        $search = is_string($search) && trim($search) !== '' && mb_strlen($search) <= self::SEARCH_MAX ? trim($search) : null;
        $words = Citation::fold((string) $search);
        $filtered = $status !== null || $search !== null;

        // The one rule for "own" (account or address), asked of the database: the address is not read into the page.
        $ownIds = SubmissionConflicts::ownedBy($user)->where('conference_id', $conference->id)->pluck('id')->all();
        // R5-43: a conflict declared as the final editor hides the row in the same way.
        $hiddenIds = SubmissionConflicts::hiddenFrom($user)->where('conference_id', $conference->id)->pluck('id')->all();
        $hidden = $rows->mapWithKeys(fn (Submission $row) => [$row->id => match (true) {
            in_array($row->id, $ownIds, true) => SubmissionConflicts::OWN,
            in_array($row->id, $hiddenIds, true) => SubmissionConflicts::DECLARED,
            default => null,
        }]);
        $shown = $rows->filter(function (Submission $row) use ($hidden, $status, $words, $filtered) {
            if ($hidden[$row->id] !== null) {
                // Never matched by a filter: a hidden row only shows in the list without filters.
                return ! $filtered;
            }

            return ($status === null || ReviewStatus::forSubmission($row) === $status)
                && ($words === '' || str_contains(Citation::fold((string) $row->title), $words)
                    || str_contains(Citation::fold((string) $row->reference), $words)
                    || str_contains(Citation::fold((string) $row->author_name), $words));
        })->values();

        return view('admin.conference.submissions.index', [
            'conference' => $conference,
            'submissions' => $shown,
            'hidden' => $hidden,
            'forAdmins' => SubmissionConflicts::onlyForAdmins($shown->pluck('id')->all()),
            'total' => $rows->count(),
            'drafts' => $drafts,
            'status' => $status,
            'search' => $search,
            'filtered' => $filtered,
            'deadline' => $conference->submissionWindow()->deadlineText(),
            // R5-11: the card "Send decisions" is for the people who may send (aggregate queries, no rows); the date is in the zone.
            'card' => $user->can('decide-submissions') ? DecisionSender::counts($conference, $user) : null,
            // R5-14: the card "Book of Abstracts" is for the conference team and admins (one count, no rows).
            'abstractsCard' => $user->can('manage-conference') ? AbstractFromSubmission::count($conference, $user) : null,
            'ownWaiting' => $user->can('manage-conference') ? AbstractFromSubmission::ownWaiting($conference, $user) : 0,
            // R5-15: what the download on the same card holds and leaves out.
            'export' => $user->can('manage-conference') ? AbstractExportCsv::counts($conference, $user) : null,
            'decisionsOn' => $conference->decisions_on?->format('j F Y'),
            'zone' => $conference->timezone,
        ]);
    }

    public function show(Request $request, Conference $conference, Submission $submission): View
    {
        $zone = $conference->timezone;
        $local = fn (?CarbonImmutable $moment) => $moment?->setTimezone($zone)->format('j F Y, H:i');
        $days = collect($submission->unavailable_days ?? [])->filter(fn ($day) => is_string($day))->sort()
            ->map(fn (string $day) => CarbonImmutable::parse($day)->format('l j F Y'))->values()->all();

        // Every review, the team sees all of them (docs/DECISIONS.md section 4). Only the columns the page needs of the reviewer.
        $reviews = $submission->reviews()
            ->with(['reviewer:id,first_name,last_name,institution,approved_at,membership_ended_at,membership_end_requested_at', 'reviewer.roles'])
            ->orderBy('assigned_at')->orderBy('id')->get();
        $free = max(0, Submission::MAX_REVIEWERS - ReviewerAssignment::placesTaken($reviews));
        $open = ReviewerAssignment::isOpenFor($submission);
        $canAssign = $request->user()->can('assignReviewers', $submission);

        // Section 2: the decision of the current round (or, when nothing is left to decide, the newest one), and the counts of
        // section 1 that the form shows. The reviews of the conference team's view are the same rows as above.
        $round = FinalDecision::currentRound($submission);
        $decisions = $submission->decisions()->with('decidedBy:id,first_name,last_name')->orderBy('round')->get();
        $decision = $round !== null ? $decisions->firstWhere('round', $round) : $decisions->last();
        // Only a person who may use the form gets the list of members.
        $pool = $canAssign && $open && $free > 0
            ? SubmissionConflicts::reviewerPool($submission)->get(['users.id', 'users.first_name', 'users.last_name', 'users.institution'])
            : collect();

        // R5-13: the contact box, only for the people the policy allows. The address goes nowhere else on the page.
        $contact = $request->user()->can('changeContact', $submission)
            ? ['contactHash' => SubmissionContact::contactHash($submission->author_name, $submission->email), 'contactEmail' => (string) $submission->email]
            : [];

        return view('admin.conference.submissions.show', $contact + [
            'reviews' => $reviews,
            'freePlaces' => $free,
            'reviewsOpen' => $open,
            'round' => $round,
            'decision' => $decision,
            'finishedReviews' => FinalDecision::finished($reviews),
            'placesTaken' => ReviewerAssignment::placesTaken($reviews),
            'results' => FinalDecision::resultsFor($round),
            'forAdmins' => $submission->editor_conflict || SubmissionConflicts::onlyForAdmins([$submission->id]) !== [],
            'savedOn' => $decision?->saved_at === null ? null : $local($decision->saved_at),
            'sentOn' => $decision?->sent_at?->setTimezone($zone)->format('j F Y'),
            'waiting' => $decision !== null && $decision->sent_at === null && $decision->send_requested_at !== null,
            // R5-11: every sent decision with its date, oldest first, in the editor's words.
            'history' => $decisions->filter(fn (SubmissionDecision $row) => $row->sent_at !== null)
                ->map(fn (SubmissionDecision $row) => ['on' => $row->sent_at->setTimezone($zone)->format('j F Y'), 'result' => SubmissionDecision::RESULTS[$row->result] ?? ''])->values()->all(),
            'preview' => $decision === null ? null : $this->preview($conference, $submission, $decision),
            'reviewerPool' => $pool,
            'conference' => $conference,
            'submission' => $submission,
            'abstract' => SubmissionForm::shownOf($submission, (int) $conference->submission_word_limit),
            'submittedOn' => $local($submission->submitted_at),
            'revisedOn' => $local($submission->revised_at),
            'days' => $days,
            'firstVersion' => $submission->firstVersion(),
            // R5-12: what the author changed in the revision.
            'changedParts' => SubmissionRevision::changedParts($submission),
        ]);
    }

    /**
     * What the e-mail to the author says, as the data of its fixed text: the same object that is sent (DecisionSender::mailFor),
     * with the link left out. Nothing typed by the final editor or the reviewers goes in: only whether there is feedback. For a
     * sent decision the due date is the one stored at sending.
     *
     * @return array<string, mixed>
     */
    private function preview(Conference $conference, Submission $submission, SubmissionDecision $decision): array
    {
        $mail = DecisionSender::mailFor($conference, $submission, $decision, null);

        return [
            'conference' => $mail->conference,
            'reference' => $mail->reference,
            'result' => $mail->result,
            'due' => $mail->due,
            'hasFeedback' => $mail->hasFeedback,
            'link' => $mail->link,
            'subject' => SubmissionDecided::subjectFor($mail->conference, $mail->reference),
        ];
    }
}
