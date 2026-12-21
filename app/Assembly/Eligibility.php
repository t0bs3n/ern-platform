<?php

namespace App\Assembly;

use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may vote in one vote (R8-11, statutes § 15): the one place that decides it, on the server, never by a hidden button.
 * `check()` answers `null` ("may vote") or the words of the refusal. The kind comes from the account now, never from the copy
 * in the attendance row, so a member made ordinary during the meeting votes in later votes. Writes nothing and logs nothing.
 *
 * Order of the reasons: "voted already" comes second, so a member who voted and then left, or whose kind changed, is told the truth.
 */
class Eligibility
{
    public const NOT_OPEN = 'This vote is not open.';

    public const VOTED = 'You have voted already in this vote.';

    public const NOT_ORDINARY = 'Only ordinary members vote (statutes § 15).';

    public const NOT_PRESENT = 'You are not on the attendance list. Press "I am present" first.';

    public const SUBJECT = 'You are the subject of this vote and do not vote on it (statutes § 7, § 4).';

    public const BOARD = 'Board members do not vote on the discharge of the board.';

    public const EXCLUDED = 'You are left out of this vote.';

    public function check(User $member, AssemblyVote $vote): ?string
    {
        $assembly = Assembly::query()->find($vote->assembly_id);
        if ($vote->status !== AssemblyVote::OPEN || $assembly === null || ! $assembly->isOpen()) {
            return self::NOT_OPEN;
        }
        if (AssemblyVoter::query()->where('vote_id', $vote->id)->where('user_id', $member->id)->exists()) {
            return self::VOTED;
        }
        $current = User::query()->find($member->id);
        if ($current === null || ! MembershipKind::mayVote($current)) {
            return self::NOT_ORDINARY;
        }
        if (! AssemblyAttendance::query()->present()->where('assembly_id', $vote->assembly_id)->where('user_id', $member->id)->exists()) {
            return self::NOT_PRESENT;
        }
        if ($vote->subject_user_id !== null && (int) $vote->subject_user_id === (int) $member->id) {
            return self::SUBJECT;
        }
        $left = AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->where('user_id', $member->id)->first();
        if ($left !== null) {
            return $left->board ? self::BOARD : self::EXCLUDED;
        }

        return null;
    }

    /**
     * The members entitled to vote in this vote, as one query: the same rule as `check()` without the vote's own status and
     * without "voted already". R8-12 counts it for "M" in "N of M have voted", R8-14 for the number present.
     *
     * @return Builder<User>
     */
    public function entitled(AssemblyVote $vote): Builder
    {
        // A discharge draft: the board in office now is left out; once open, only the stored rows count (the board is fixed at opening).
        $board = $vote->status === AssemblyVote::DRAFT && VoteTopic::fromVote($vote->topic)?->leavesOutBoard() ? VoteTopic::boardAccountIds() : [];

        return User::query()
            ->whereNotNull('approved_at')
            ->whereNull('membership_ended_at')
            ->whereNull('membership_end_requested_at')
            ->where('membership_kind', MembershipKind::Ordinary->value)
            ->whereIn('id', AssemblyAttendance::query()->present()->where('assembly_id', $vote->assembly_id)->select('user_id'))
            ->when($vote->subject_user_id !== null, fn (Builder $query) => $query->where('id', '!=', $vote->subject_user_id))
            ->whereNotIn('id', AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->select('user_id'))
            ->when($board !== [], fn (Builder $query) => $query->whereNotIn('id', $board));
    }
}
