<?php

namespace App\Conference;

use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Choosing and removing the reviewers of a submission (R5-08). Both actions lock the submission row first (the order every
 * later task of release 5 uses), look at the rows again inside the lock and write their content log lines in the same
 * transaction. A refusal throws a ReviewerAssignmentException with the sentence for the person: one sentence for every
 * refused person, never naming why (the author, a declared conflict, a missing role, an ended account).
 *
 * Places: a place is taken by a finished review or by an open one whose reviewer can still review. A handed-back row
 * (`conflict`) and an open row whose reviewer left, lost the role or asked to end the membership take none. assign() deletes
 * such open rows first, so there are never more than two rows that are not `conflict`.
 */
final class ReviewerAssignment
{
    public const CLOSED = 'The reviewers can no longer be changed for this submission.';

    public const FULL = 'This submission has its reviewers.';

    public const NOT_IN_LIST = 'Please choose from the list.';

    /**
     * Whether the reviewers of this submission may still be chosen or removed, and a review still saved or handed back: it is
     * submitted and no round-1 decision is saved (a saved row counts, sent or not; removing it with "Change the decision" opens
     * the reviews again). The one place for the rule.
     *
     * If the model carries the attribute `has_round_one_decision` (from `withExists()`), that value is used, so a list does not
     * ask once per row. Otherwise one `exists()` query runs. Every writer (assign, remove, OwnReview, FinalDecision) uses the
     * freshly locked row, which never carries the attribute, so it always asks the database inside the lock. Only the read pages
     * use the preloaded value.
     */
    public static function isOpenFor(Submission $submission): bool
    {
        if ($submission->status !== Submission::SUBMITTED) {
            return false;
        }
        if (array_key_exists('has_round_one_decision', $submission->getAttributes())) {
            return ! (bool) $submission->getAttribute('has_round_one_decision');
        }

        return ! SubmissionDecision::query()->where('submission_id', $submission->id)->where('round', 1)->exists();
    }

    /**
     * Places taken: finished reviews and open ones whose reviewer can still review. The reviews need `reviewer.roles` loaded.
     *
     * @param  iterable<SubmissionReview>  $reviews
     */
    public static function placesTaken(iterable $reviews): int
    {
        $taken = 0;
        foreach ($reviews as $review) {
            if ($review->status === SubmissionReview::DONE || ($review->status === SubmissionReview::OPEN && ! $review->isStale())) {
                $taken++;
            }
        }

        return $taken;
    }

    /**
     * @param  list<int>  $ids  the chosen user ids, whole numbers without repeats
     * @return list<User> the new reviewers, in the order of the ids
     *
     * @throws ReviewerAssignmentException
     */
    public function assign(Submission $submission, User $by, array $ids): array
    {
        return DB::transaction(function () use ($submission, $by, $ids): array {
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
            if (! self::isOpenFor($locked)) {
                throw new ReviewerAssignmentException(self::CLOSED);
            }

            $reviews = $locked->reviews()->with('reviewer.roles')->get();
            foreach ($reviews as $review) {
                if ($review->isStale()) {
                    $review->delete();
                    ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::UNASSIGNED, $by->id, $locked->id);
                }
            }
            $free = Submission::MAX_REVIEWERS - self::placesTaken($reviews->filter(fn (SubmissionReview $review) => ! $review->isStale()));
            if ($free <= 0) {
                throw new ReviewerAssignmentException(self::FULL);
            }
            if ($ids === [] || count($ids) > $free) {
                throw new ReviewerAssignmentException($free === 1 ? 'Please choose one reviewer.' : 'Please choose one or two reviewers.');
            }

            // One list for the form and for this check; the author is asked again by the same rule that hides their own page.
            $chosen = SubmissionConflicts::reviewerPool($locked)->whereIn('users.id', $ids)->get()->keyBy('id');
            $people = [];
            foreach ($ids as $id) {
                $person = $chosen->get($id);
                if ($person === null || SubmissionConflicts::isOwn($person, $locked)) {
                    throw new ReviewerAssignmentException(self::NOT_IN_LIST);
                }
                $people[] = $person;
            }

            try {
                foreach ($people as $person) {
                    (new SubmissionReview)->forceFill([
                        'submission_id' => $locked->id,
                        'reviewer_id' => $person->id,
                        'assigned_by' => $by->id,
                        'status' => SubmissionReview::OPEN,
                        'assigned_at' => now(),
                    ])->save();
                    ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::ASSIGNED, $by->id, $locked->id);
                }
            } catch (UniqueConstraintViolationException) {
                // The same person twice, for example by a double click: the answer is the same as for any wrong choice.
                throw new ReviewerAssignmentException(self::NOT_IN_LIST);
            }

            return $people;
        });
    }

    /**
     * Removes an open assignment. A finished review stays; a handed-back row has nothing to remove.
     *
     * @throws ReviewerAssignmentException
     */
    public function remove(SubmissionReview $review, User $by): void
    {
        DB::transaction(function () use ($review, $by): void {
            $submission = Submission::query()->whereKey($review->submission_id)->lockForUpdate()->firstOrFail();
            $row = SubmissionReview::query()->where('submission_id', $submission->id)->whereKey($review->id)->first();
            if ($row === null || $row->status === SubmissionReview::CONFLICT) {
                throw new ReviewerAssignmentException('There is nothing to remove.', missing: true);
            }
            if (! self::isOpenFor($submission)) {
                throw new ReviewerAssignmentException(self::CLOSED);
            }
            if ($row->status === SubmissionReview::DONE) {
                throw new ReviewerAssignmentException('A finished review stays.');
            }

            $row->delete();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::UNASSIGNED, $by->id, $submission->id);
        });
    }
}
