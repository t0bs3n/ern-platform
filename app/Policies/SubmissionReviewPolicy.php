<?php

namespace App\Policies;

use App\Conference\SubmissionConflicts;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may open one review of "My reviews" (R5-09): only the reviewer of this row. The route's gate `review-submissions` comes first.
 */
class SubmissionReviewPolicy
{
    /**
     * The order matters. 404 for everything that is not the person's own live assignment, an admin included: another person's row,
     * a handed-back row, a draft, a person who can no longer review (lost the role, sent "End my membership"). Then 403 for the
     * person's own submission, which is possible only after an address change, or one for which they declared a conflict as the final editor (R5-43) or as a reviewer (R5-45). Otherwise allowed.
     */
    public function review(User $user, SubmissionReview $review): bool|Response
    {
        $submission = $review->submission;
        if ($review->reviewer_id === null || (int) $review->reviewer_id !== (int) $user->id
            || $review->status === SubmissionReview::CONFLICT
            || $submission === null || $submission->isDraft()
            || ! SubmissionConflicts::canReview($user)) {
            return Response::denyAsNotFound();
        }

        return SubmissionConflicts::isHidden($user, $submission) ? false : true;
    }
}
