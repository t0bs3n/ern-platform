<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whose own submission it is (R5-02). Nobody sees, reviews or decides the submission they wrote: by the link to the account, or
 * by the address of the account (any case). There is no exception for an admin. R5-08 adds who can review and the pool of
 * reviewers for one submission: the one place for "can this member be asked to review" and "who may be offered".
 */
final class SubmissionConflicts
{
    public const OWN = 'Your own submission';

    public const DECLARED = 'You declared a conflict of interest';

    public static function isOwn(User $user, Submission $submission): bool
    {
        if ($submission->user_id !== null && (int) $submission->user_id === (int) $user->id) {
            return true;
        }
        $address = self::address($user);

        return $address !== '' && $address === mb_strtolower(trim((string) $submission->email));
    }

    /**
     * What the review team's pages hide from this person (R5-43): their own submission, and one for which they declared a conflict
     * of interest, as the final editor or by handing back a review (R5-45). It follows the person, not the role: giving the role away opens nothing.
     */
    public static function isHidden(User $user, Submission $submission): bool
    {
        return self::isOwn($user, $submission) || self::declared($user, $submission);
    }

    /**
     * The words that stand in a list instead of a hidden submission, or null when it is not hidden. One question to the database
     * for the whole list.
     *
     * @param  iterable<Submission>  $submissions
     * @return array<int, ?string> by submission id
     */
    public static function hiddenTexts(User $user, iterable $submissions): array
    {
        $declared = DB::table('submission_editor_conflicts')->where('user_id', $user->id)->pluck('submission_id')->map(fn ($id) => (int) $id)->all();
        $texts = [];
        foreach ($submissions as $submission) {
            $texts[$submission->id] = match (true) {
                self::isOwn($user, $submission) => self::OWN,
                in_array((int) $submission->id, $declared, true) => self::DECLARED,
                default => null,
            };
        }

        return $texts;
    }

    /** True when this person declared a conflict of interest for this submission. */
    public static function declared(User $user, Submission $submission): bool
    {
        return DB::table('submission_editor_conflicts')->where('submission_id', $submission->id)->where('user_id', $user->id)->exists();
    }

    /**
     * The same rule as isHidden(), asked of the database.
     *
     * @return Builder<Submission>
     */
    public static function hiddenFrom(User $user): Builder
    {
        return Submission::query()->where(fn (Builder $query) => $query
            ->whereIn('id', self::ownedBy($user)->select('id'))
            ->orWhereIn('id', DB::table('submission_editor_conflicts')->where('user_id', $user->id)->select('submission_id')));
    }

    /**
     * Those of the submissions that every holder of the final editor role is kept away from: their own, or a conflict of
     * interest that they declared, also by handing back a review (R5-45). Only an admin can decide them, and the pages say so
     * (R1-86). Without a final editor the list is empty: then nobody is kept away.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function onlyForAdmins(array $ids): array
    {
        $editors = User::query()->whereRelation('roles', 'role', Role::FinalEditor->value)->whereNull('membership_ended_at')->get();
        if ($ids === [] || $editors->isEmpty()) {
            return [];
        }
        foreach ($editors as $editor) {
            $ids = array_values(array_intersect($ids, self::hiddenFrom($editor)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all()));
        }

        return $ids;
    }

    /**
     * Before the address of an account changes (R5-42): submissions that only the address marks as this person's own are linked
     * to the account, so they stay their own and their reviews stay hidden. The address belongs to the account, so this is no
     * guess (Tobi, 22 December 2026). For people of the review team only: nobody else could see reviews. Call it inside the
     * transaction that changes the address. `updated_at` stays.
     */
    public static function linkByAddress(User $user): void
    {
        if (! self::inReviewTeam($user)) {
            return;
        }
        // The ids first, without a lock: the search by address has no index and would lock the whole table.
        $ids = self::withAddressOf($user)->whereNull('user_id')->pluck('id')->all();
        if ($ids !== []) {
            DB::table('submissions')->whereIn('id', $ids)->whereNull('user_id')->update(['user_id' => $user->id]);
            // A draft can be saved without a name, and the form of a signed-in member does not ask for one.
            DB::table('submissions')->whereIn('id', $ids)->where('user_id', $user->id)
                ->where(fn ($query) => $query->whereNull('author_name')->orWhere('author_name', ''))
                ->update(['author_name' => mb_substr($user->full_name, 0, SubmissionForm::NAME)]);
        }
    }

    /**
     * True when a submission of another account carries this person's address, and the person could see its reviews through a
     * role. It cannot be linked to two accounts, so a change of the address would open the reviews: it is refused.
     */
    public static function heldByAnotherAccount(User $user): bool
    {
        return self::inReviewTeam($user) && self::withAddressOf($user)->whereNotNull('user_id')->where('user_id', '!=', $user->id)->exists();
    }

    private static function inReviewTeam(User $user): bool
    {
        return $user->roles()->whereIn('role', array_map(fn (Role $role) => $role->value,
            [...Permissions::GATES['see-submissions'], ...Permissions::GATES['review-submissions'], ...Permissions::GATES['decide-submissions']]))->exists();
    }

    /**
     * The comparison of an address, letter by letter. MariaDB takes "ü" for "u", so without this jörg@ would own what jorg@ sent
     * (R1-83). `reviewerPool()` keeps the loose comparison on purpose: there it only leaves one more person out.
     */
    public static function sameAddress(string $column): string
    {
        $exact = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? ' collate utf8mb4_bin' : '';

        return 'lower(trim('.$column.')) = ?'.$exact;
    }

    /** @return Builder<Submission> */
    private static function withAddressOf(User $user): Builder
    {
        $address = self::address($user);

        return $address === '' ? Submission::query()->whereRaw('0 = 1') : Submission::query()->whereRaw(self::sameAddress('email'), [$address]);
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
                $query->orWhereRaw(self::sameAddress('email'), [$address]);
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
     * never again (question 2), and so does a conflict declared as the final editor (R5-43). One list for the form and for the check of the chosen ids.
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
        })->whereNotExists(function ($query) use ($submission) {
            $query->selectRaw('1')->from('submission_editor_conflicts')
                ->whereColumn('submission_editor_conflicts.user_id', 'users.id')
                ->where('submission_editor_conflicts.submission_id', $submission->id);
        })->orderBy('last_name')->orderBy('first_name')->orderBy('users.id');
    }

    private static function address(User $user): string
    {
        return mb_strtolower(trim((string) $user->email));
    }
}
