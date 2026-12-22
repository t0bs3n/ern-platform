<?php

namespace App\Http\Controllers\Admin;

use App\Conference\OwnReview;
use App\Conference\ReviewerAssignment;
use App\Conference\ReviewerAssignmentException;
use App\Conference\SubmissionConflicts;
use App\Conference\SubmissionForm;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReviewRequest;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * "My reviews" and the review form (R5-09), for the reviewer. The routes carry `can:review-submissions`, and the pages of one row
 * also `can:review,review` (App\Policies\SubmissionReviewPolicy: only the row's own reviewer; everything else answers 404).
 * The work and the content log lines are in App\Conference\OwnReview. A reviewer sees only their own row and the abstract
 * (names and institutions, never the e-mail address), never another review, a decision or the internal status.
 */
class MyReviewsController extends Controller
{
    public function __construct(private readonly OwnReview $own) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $rows = collect();
        // A member who sent "End my membership" or lost the role has no rows (their rows answer 404).
        if (SubmissionConflicts::canReview($user)) {
            $rows = SubmissionReview::query()->where('reviewer_id', $user->id)
                ->whereIn('status', [SubmissionReview::OPEN, SubmissionReview::DONE])
                ->with([
                    // The decision flag is read here for every row at once: ReviewerAssignment::isOpenFor() uses it and asks nothing more.
                    'submission' => fn ($submission) => $submission->select(['id', 'conference_id', 'reference', 'title', 'strand', 'format', 'status', 'user_id', 'email', 'before_revision'])
                        ->withExists(['decisions as has_round_one_decision' => fn ($decisions) => $decisions->where('round', 1)]),
                    'submission.conference:id,submission_deadline_at',
                ])->get()
                ->filter(fn (SubmissionReview $row) => $row->submission !== null && ! $row->submission->isDraft())
                // An unfinished review of a submission that was decided is of no use any more.
                ->filter(fn (SubmissionReview $row) => $row->status === SubmissionReview::DONE || ReviewerAssignment::isOpenFor($row->submission))
                ->sort(function (SubmissionReview $a, SubmissionReview $b) {
                    $byDeadline = ($b->submission->conference?->submission_deadline_at?->getTimestamp() ?? 0) <=> ($a->submission->conference?->submission_deadline_at?->getTimestamp() ?? 0);

                    return $byDeadline !== 0 ? $byDeadline : strnatcmp((string) $a->submission->reference, (string) $b->submission->reference);
                })->values();
        }

        $texts = SubmissionConflicts::hiddenTexts($user, $rows->pluck('submission'));

        return view('admin.conference.reviews.index', [
            'rows' => $rows,
            // Why a row is not opened: null, or the words that stand there instead.
            'hidden' => $rows->mapWithKeys(fn (SubmissionReview $row) => [$row->id => $texts[$row->submission_id]]),
        ]);
    }

    public function show(SubmissionReview $review): View
    {
        $submission = $this->submissionOf($review);

        return view('admin.conference.reviews.show', [
            'review' => $review,
            'submission' => $submission,
            'abstract' => SubmissionForm::shownAsReviewed($submission, (int) $submission->conference->submission_word_limit),
            'canChange' => ReviewerAssignment::isOpenFor($submission),
            'conflictRule' => trim((string) config('ern.review.conflict_rule')),
        ]);
    }

    public function update(ReviewRequest $request, SubmissionReview $review): RedirectResponse
    {
        $data = $request->validated();

        try {
            $this->own->save($review, $request->user(), (string) $data['recommendation'], (string) $data['comments']);
        } catch (ReviewerAssignmentException $refusal) {
            abort_if($refusal->missing, 404);

            return redirect()->route('admin.conference.reviews.show', $review)->withErrors(['review' => $refusal->getMessage()]);
        }

        return redirect()->route('admin.conference.reviews.show', $review)
            ->with('status', 'Your review is saved. You can change it until the final editor decides.');
    }

    /** The confirmation page. A GET changes nothing. */
    public function conflict(SubmissionReview $review): View
    {
        $submission = $this->submissionOf($review);

        return view('admin.conference.reviews.conflict', [
            'review' => $review,
            'submission' => $submission,
            'canChange' => ReviewerAssignment::isOpenFor($submission),
        ]);
    }

    public function confirmConflict(Request $request, SubmissionReview $review): RedirectResponse
    {
        try {
            $this->own->handBack($review, $request->user());
        } catch (ReviewerAssignmentException $refusal) {
            abort_if($refusal->missing, 404);

            return redirect()->route('admin.conference.reviews.show', $review)->withErrors(['review' => $refusal->getMessage()]);
        }

        return redirect()->route('admin.conference.reviews.index')->with('status', 'Handed back. The conference team chooses someone else.');
    }

    /**
     * The session ran out while the form was open (419, see bootstrap/app.php): a page of its own with only the comments that were
     * posted, to copy. No abstract, no title and no lookup of the row, so that a post that cannot be trusted learns nothing. The
     * caller has checked that the post comes from the site itself.
     */
    public static function expired(Request $request): Response
    {
        return response()->view('admin.conference.reviews.expired', ['comments' => Input::text($request->input('comments'))], 419);
    }

    /**
     * The sign-in ran out while the form was open (R5-40): the same page with the posted text read-only, built from the post alone.
     * Nothing is looked up, kept or logged. The caller has checked that the post comes from the site itself.
     */
    public static function signedOut(Request $request): Response
    {
        return response()->view('admin.conference.reviews.expired', ['comments' => Input::text($request->input('comments')), 'signedOut' => true], 419)->header('Cache-Control', 'no-store, private');
    }

    private function submissionOf(SubmissionReview $review): Submission
    {
        $review->loadMissing('submission.conference');

        return $review->submission;
    }
}
