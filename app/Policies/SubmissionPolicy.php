<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may open one submission on the team's pages (R5-07): the roles of the gate `see-submissions`, and never their own
 * submission, an admin included, nor one for which they declared a conflict of interest as the final editor (R5-43) or as a reviewer (R5-45). The one place that later tasks (R5-08, R5-10, R5-13) reuse for "not their own" and "not a draft".
 */
class SubmissionPolicy
{
    /** The order matters: the role, then "own" (403), then a draft (404: unfinished private work does not exist for the team). */
    public function view(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(...Permissions::GATES['see-submissions']) || SubmissionConflicts::isHidden($user, $submission)) {
            return false;
        }

        return $submission->isDraft() ? Response::denyAsNotFound() : true;
    }

    /**
     * Who may choose and remove the reviewers (R5-08): the roles of `manage-conference`, then the same rules as view(): never
     * their own submission (403), never a draft (404). No new gate.
     */
    public function assignReviewers(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(...Permissions::GATES['manage-conference'])) {
            return false;
        }

        return $this->view($user, $submission);
    }

    /**
     * Who may save, send for preview and change the final decision (R5-10): the roles of `decide-submissions` (else 403), then the
     * same rules as view(): never their own submission (403, an admin included), never a draft (404). While `editor_conflict` is
     * set, nobody who holds the final editor role decides, even if that person is also an admin; an admin without the role passes.
     */
    public function decide(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(...Permissions::GATES['decide-submissions'])) {
            return false;
        }
        $view = $this->view($user, $submission);
        if ($view !== true) {
            return $view;
        }

        return ! ($submission->editor_conflict && $user->hasRole(Role::FinalEditor));
    }

    /** "I cannot decide this: conflict of interest": only the holder of the final editor role, then the rules of view(). Pressed twice, the second press passes too: it changes nothing. */
    public function declareEditorConflict(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(Role::FinalEditor)) {
            return $submission->isDraft() ? Response::denyAsNotFound() : false;
        }

        return SubmissionConflicts::declared($user, $submission) ?: $this->view($user, $submission);
    }

    /** "Let the final editor decide again": only an admin who does not hold the final editor role (Tobi: another admin), then the rules of view(). */
    public function clearEditorConflict(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(Role::Admin) || $user->hasRole(Role::FinalEditor)) {
            return $submission->isDraft() ? Response::denyAsNotFound() : false;
        }

        return $this->view($user, $submission);
    }

    /**
     * Who may change the corresponding author's name or address and make a new private link (R5-13): the roles of `manage-conference`
     * (else 403), then the same rules as view(): never their own submission (403, an admin included), never a draft (404).
     */
    public function changeContact(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(...Permissions::GATES['manage-conference'])) {
            return false;
        }

        return $this->view($user, $submission);
    }

    /**
     * Who may delete a submission at once (R5-13): admins only (else 403), then the rules of view(): never their own submission
     * (403, before any password page), never a draft (404).
     */
    public function delete(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(Role::Admin)) {
            return false;
        }

        return $this->view($user, $submission);
    }
}
