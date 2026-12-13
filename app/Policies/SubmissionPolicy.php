<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Conference\SubmissionConflicts;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may open one submission on the team's pages (R5-07): the roles of the gate `see-submissions`, and never their own
 * submission, an admin included. The one place that later tasks (R5-08, R5-10, R5-13) reuse for "not their own" and "not a draft".
 */
class SubmissionPolicy
{
    /** The order matters: the role, then "own" (403), then a draft (404: unfinished private work does not exist for the team). */
    public function view(User $user, Submission $submission): bool|Response
    {
        if (! $user->hasRole(...Permissions::GATES['see-submissions']) || SubmissionConflicts::isOwn($user, $submission)) {
            return false;
        }

        return $submission->isDraft() ? Response::denyAsNotFound() : true;
    }
}
