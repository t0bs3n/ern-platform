<?php

namespace App\Members;

use App\Models\MemberMailing;
use App\Models\User;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who receives an e-mail to all members (R8-05): the one place that decides it. Approved members whose
 * membership has not ended and who have not asked to end it, the same rule as the member export (R8-03),
 * decided by Tobi on 9 December 2026. Imported members without a password count, and so do members who
 * switched on "invitations by post" (the switch only matters for invitations, R8-08).
 * The page that states the number and the sending command (R8-06) both use this query, and nothing else.
 * R8-06 adds the cursor order. R8-08: an invitation goes by e-mail to `byEmail()` and the members of `byPost()` are invited
 * by letter. The two lists are the two halves of `query()`, and nothing else decides it.
 */
final class MailingRecipients
{
    /** @return Builder<User> */
    public function query(): Builder
    {
        return User::query()
            ->whereNotNull('approved_at')
            ->whereNull('membership_ended_at')
            ->whereNull('membership_end_requested_at');
    }

    /** @return Builder<User> Members who get the invitation by e-mail: no post switch. */
    public function byEmail(): Builder
    {
        return $this->query()->where('invite_by_post', false);
    }

    /** @return Builder<User> Members who get the invitation by letter: the post switch is on. */
    public function byPost(): Builder
    {
        return $this->query()->where('invite_by_post', true);
    }

    /**
     * @return Builder<User> Members approved or imported after the invitation finished: they never got it. Nobody while it is not finished.
     *                       The page "Invite in writing" and the line on the overview (R8-21) both use this one rule.
     */
    public function joinedAfter(MemberMailing $mailing): Builder
    {
        $query = $this->query();

        return $mailing->finished_at === null ? $query->whereRaw('1 = 0') : $query->where(fn (Builder $q) => $q->where('approved_at', '>', $mailing->finished_at)
            // The member import keeps the old "member since" day as approved_at (R1-19), so the day of the import counts as well.
            ->orWhere('imported_at', '>', $mailing->finished_at));
    }

    /**
     * @return Builder<User> Current members whose first or last name holds every word of the search. The one search by name for the attendance
     *                       list (R8-10), the boxes of a vote (R8-12) and the link of an About Us entry (R8-18).
     */
    public function named(string $search): Builder
    {
        $query = $this->query();
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = Like::contains($word);
            $query->where(fn (Builder $either) => $either->whereRaw("first_name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("last_name LIKE ? ESCAPE '!'", [$like]));
        }

        return $query;
    }

    public function count(): int
    {
        return $this->query()->count();
    }
}
