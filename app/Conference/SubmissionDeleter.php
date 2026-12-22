<?php

namespace App\Conference;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a submission at once, on request (R5-13), by an admin. The row is locked first (of its conference only), the person is read
 * again with the roles, and the role, "not their own" and "not a draft" are checked again. The reviews and decisions go by the
 * database's own cascade (`cascadeOnDelete` on `submission_reviews` and `submission_decisions`), so the rule "a sent decision is
 * never deleted" of the model is not touched. The abstract made from the submission (`conference_abstract_id` lives on the
 * submission) stays untouched. The conference's counter of numbers is not changed: a number is never given again. The log line holds
 * the actor and the submission id. The record of a restore (R5-19) gets its line after the commit, by the caller of `delete()`.
 * `remove()` is the one place that removes the row, shared with the daily rule (R5-18), which writes no record line.
 */
final class SubmissionDeleter
{
    /**
     * Deletes the submission and writes the log line, in one transaction. Returns the creation time of the row (unix seconds) for the
     * record line, or null when the row is gone already.
     *
     * @throws SubmissionContactRefused 403 for a role or an own submission, 404 for a draft
     */
    public static function delete(Submission $submission, User $by): ?int
    {
        return DB::transaction(function () use ($submission, $by): ?int {
            $locked = Submission::query()->where('conference_id', $submission->conference_id)->whereKey($submission->id)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }
            $person = User::query()->with('roles')->find($by->id);
            if ($person === null || ! $person->hasRole(Role::Admin) || SubmissionConflicts::isHidden($person, $locked)) {
                throw new SubmissionContactRefused('submission', '', 403);
            }
            if ($locked->isDraft()) {
                throw new SubmissionContactRefused('submission', '', 404);
            }

            $created = (int) $locked->created_at?->getTimestamp();
            self::remove($locked);
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DELETED, $person->id, $locked->id);

            return $created;
        });
    }

    /** Removes one locked row. Its reviews and decisions go with it (database cascade); an abstract made from it stays. */
    public static function remove(Submission $locked): void
    {
        $locked->delete();
    }
}
