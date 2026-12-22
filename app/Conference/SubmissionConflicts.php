<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose own submission it is (R5-02). Nobody sees, reviews or decides the submission they wrote: by the link to the account, or
 * by the address of the account (any case). There is no exception for an admin. R5-08 adds who can review and the pool of
 * reviewers for one submission: the one place for "can this member be asked to review" and "who may be offered".
 */
final class SubmissionConflicts
{
    public static function isOwn(User $user, Submission $submission): bool
    {
        if ($submission->user_id !== null && (int) $submission->user_id === (int) $user->id) {
            return true;
        }
        $address = self::address($user);

        return $address !== '' && $address === mb_strtolower(trim((string) $submission->email));
    }

    /**
     * True when only the address of the account marks a submission as this person's own (it was sent without signing in, or from another account that named this address), and
     * the person could see reviews of others through a role. Then a change of the address would open their own reviews to them
     * (R5-42). SubmissionContact refuses the same change from the other side.
     */
    public static function hiddenByAddressOnly(User $user): bool
    {
        $address = self::address($user);

        return $address !== '' && $user->roles()->whereIn('role', array_map(fn (Role $role) => $role->value,
            [...Permissions::GATES['see-submissions'], ...Permissions::GATES['review-submissions'], ...Permissions::GATES['decide-submissions']]))->exists()
            && Submission::query()->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->id))->whereRaw('lower(trim(email)) = ?', [$address])->exists();
    }

    /**
     * The submissions of this person by the same rule, for the member's list (R5-07) and the counts (R5-17).
     *
     * @return Builder<Submission>
     */
    public static function ownedBy(User $user): Builder
    {
        // An unsaved user has no id: `user_id is null` would match every unlinked submission.
        if ($user->id === null) {
            return Submission::query()->whereRaw('0 = 1');
        }
        $address = self::address($user);

        return Submission::query()->where(function (Builder $query) use ($user, $address): void {
            $query->where('user_id', $user->id);
            if ($address !== '') {
                // Lower case on both sides: a stored address typed in another case is still the same person's.
                $query->orWhereRaw('lower(trim(email)) = ?', [$address]);
            }
        });
    }

    /**
     * Members who can be asked to review: approved, membership not ended, no "End my membership" sent, and holding the role
     * Reviewer. The same rule as canReview(), asked of the database (R5-08).
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    public static function reviewers(Builder $users): Builder
    {
        return $users->whereNotNull('approved_at')->whereNull('membership_ended_at')->whereNull('membership_end_requested_at')
            ->whereIn('users.id', UserRole::query()->where('role', Role::Reviewer->value)->select('user_id'));
    }

    /** The same rule for one loaded member. `hasRole()` already needs an approved member whose membership has not ended. */
    public static function canReview(User $user): bool
    {
        return $user->membership_end_requested_at === null && $user->hasRole(Role::Reviewer);
    }

    /**
     * Who may be offered as a reviewer of this submission: a member who can review, not the author (by account or by address,
     * any case), and nobody who has any row on it. A row that is open or done means the person was asked; a `conflict` row means
     * never again (question 2). One list for the form and for the check of the chosen ids.
     *
     * @return Builder<User>
     */
    public static function reviewerPool(Submission $submission): Builder
    {
        $pool = self::reviewers(User::query());
        if ($submission->user_id !== null) {
            $pool->where('users.id', '!=', $submission->user_id);
        }
        $address = mb_strtolower(trim((string) $submission->email));
        if ($address !== '') {
            $pool->whereRaw('lower(trim(users.email)) != ?', [$address]);
        }

        return $pool->whereNotExists(function ($query) use ($submission) {
            $query->selectRaw('1')->from('submission_reviews')
                ->whereColumn('submission_reviews.reviewer_id', 'users.id')
                ->where('submission_reviews.submission_id', $submission->id);
        })->orderBy('last_name')->orderBy('first_name')->orderBy('users.id');
    }

    private static function address(User $user): string
    {
        return mb_strtolower(trim((string) $user->email));
    }
}
