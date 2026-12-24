<?php

namespace App\Conference;

use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The reviewer's own two actions on a review (R5-09): save it and hand it back. The second writer of `submission_reviews`
 * beside ReviewerAssignment, with the same order: lock the submission row first, read the row again inside the lock (it is still
 * this person's, not handed back, and the person can still review), ask ReviewerAssignment::isOpenFor() (the one rule for "can
 * still be changed"; R5-10 adds the saved decision there), write, and write the content log line in the same transaction.
 * The log line holds ids only: never a recommendation or a word of the comments.
 */
final class OwnReview
{
    public const CLOSED = 'The final editor has decided. Your review can no longer be changed.';

    /**
     * Saves the recommendation and the comments (every save sets `completed_at` again).
     *
     * @throws ReviewerAssignmentException `missing` when the row is gone or no longer the person's (the page answers 404)
     */
    public function save(SubmissionReview $review, User $by, string $recommendation, string $comments): void
    {
        $this->inLock($review, $by, function (SubmissionReview $row, Submission $submission) use ($recommendation, $comments, $by): void {
            $row->forceFill([
                'status' => SubmissionReview::DONE,
                'recommendation' => $recommendation,
                'comments' => $comments,
                'completed_at' => now(),
            ])->save();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::REVIEWED, $by->id, $submission->id);
        });
    }

    /**
     * Hands the assignment back: the row becomes `conflict` and its text is emptied. `reviewer_id` stays: it keeps the person out
     * of SubmissionConflicts::reviewerPool() for this submission for good. No reason is asked or stored.
     *
     * @throws ReviewerAssignmentException
     */
    public function handBack(SubmissionReview $review, User $by): void
    {
        $this->inLock($review, $by, function (SubmissionReview $row, Submission $submission) use ($by): void {
            $row->forceFill([
                'status' => SubmissionReview::CONFLICT,
                'recommendation' => null,
                'comments' => null,
                'completed_at' => null,
            ])->save();
            // The conflict belongs to the person, whatever other role they hold (R5-45): the submission is closed to them.
            DB::table('submission_editor_conflicts')->insertOrIgnore(['submission_id' => $submission->id, 'user_id' => $by->id]);
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::CONFLICT, $by->id, $submission->id);
        });
    }

    /** @param  callable(SubmissionReview, Submission): void  $write */
    private function inLock(SubmissionReview $review, User $by, callable $write): void
    {
        DB::transaction(function () use ($review, $by, $write): void {
            $submission = Submission::query()->whereKey($review->submission_id)->lockForUpdate()->first();
            $row = $submission === null ? null : SubmissionReview::query()
                ->whereKey($review->id)->where('submission_id', $submission->id)->where('reviewer_id', $by->id)
                ->whereIn('status', [SubmissionReview::OPEN, SubmissionReview::DONE])->first();
            // The person as they are now: a role or the membership may have gone since the page was opened.
            $person = User::query()->with('roles')->find($by->id);
            if ($row === null || $submission === null || $submission->isDraft() || $person === null
                || ! SubmissionConflicts::canReview($person) || SubmissionConflicts::isHidden($person, $submission)) {
                throw new ReviewerAssignmentException('There is nothing to change here.', missing: true);
            }
            if (! ReviewerAssignment::isOpenFor($submission)) {
                throw new ReviewerAssignmentException(self::CLOSED);
            }

            $write($row, $submission);
        });
    }
}
