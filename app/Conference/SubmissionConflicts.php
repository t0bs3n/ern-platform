<?php

namespace App\Conference;

use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose own submission it is (R5-02). Nobody sees, reviews or decides the submission they wrote: by the link to the account, or
 * by the address of the account (any case). There is no exception for an admin. R5-08 adds the reviewer pool and the declared
 * conflicts to this class.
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

    private static function address(User $user): string
    {
        return mb_strtolower(trim((string) $user->email));
    }
}
