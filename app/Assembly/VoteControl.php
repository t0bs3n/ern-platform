<?php

namespace App\Assembly;

use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\AssemblyVoter;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Opening, closing and canceling a vote, and the one number an admin may see while it is open (R8-12). Counts voters for "N of M
 * have voted" (a plain count of rows, never a count per answer or candidate) and deletes voters and ballots when a vote is
 * canceled. It is on the allow-list of `BallotSecrecyTest` for that and nothing else; it never calls `Tally`.
 *
 * Open, close and cancel lock the assembly row first, then the vote row (the order of casting and attendance), and read both
 * statuses inside the locks. So no vote opens while the assembly ends, and no ballot can arrive after a vote is closed or canceled
 * (`CastBallot` locks the vote row too). An election with one candidate for one place becomes a question when it opens (R8-31). Each answers `null` or the words of the refusal. The log lines hold the vote id only.
 */
class VoteControl
{
    public const NOT_IN_SESSION = 'Votes can be opened, closed or canceled only while the assembly is in session.';

    public const NOT_A_DRAFT = 'Only a draft vote can be opened.';

    public const NOT_OPEN = 'This vote is not open.';

    public const CANNOT_CANCEL = 'Only a draft or an open vote can be canceled.';

    public const NO_WORDING = 'Enter the wording or the office first.';

    public const NO_SUBJECT = 'Choose the member this vote is about.';

    public const NO_CANDIDATES = 'Add at least one candidate.';

    public function __construct(private readonly Eligibility $eligibility, private readonly VoteResult $result) {}

    public function open(Assembly $assembly, AssemblyVote $vote, User $admin): ?string
    {
        return $this->inSession($assembly, $vote, function (Assembly $locked, AssemblyVote $row) use ($admin): ?string {
            if (! $row->isDraft()) {
                return self::NOT_A_DRAFT;
            }
            $problem = $this->problem($locked, $row);
            if ($problem !== null) {
                return $problem;
            }
            $values = ['status' => AssemblyVote::OPEN, 'opened_at' => CarbonImmutable::now('UTC'), 'opened_by' => $admin->id];
            // One candidate for one place: the vote is held as a question (R8-31). Same save as opening, so no ballot sees the old kind.
            if ($row->isElection() && (int) $row->places === 1 && AssemblyCandidate::query()->where('vote_id', $row->id)->count() === 1) {
                $values['kind'] = AssemblyVote::QUESTION;
            }
            $row->forceFill($values)->save();
            // The board in office now is fixed as left out; a later change of the board changes nothing (R8-36).
            if (VoteTopic::fromVote($row->topic)?->leavesOutBoard() && $row->kind === AssemblyVote::QUESTION) {
                foreach (VoteTopic::boardAccountIds() as $id) {
                    DB::table('assembly_vote_exclusions')->updateOrInsert(['vote_id' => $row->id, 'user_id' => $id], ['board' => true]);
                }
            }
            MemberAdminLog::write(MemberAdminLog::VOTE_OPENED, $admin->id, null, null, 'vote:'.$row->id);

            return null;
        });
    }

    /** Closes an open vote and writes its counts in the same transaction. A refusal (the counts do not match) writes nothing and the vote stays open. */
    public function close(Assembly $assembly, AssemblyVote $vote, User $admin): ?string
    {
        return $this->inSession($assembly, $vote, function (Assembly $locked, AssemblyVote $row) use ($admin): ?string {
            if (! $row->isOpen()) {
                return self::NOT_OPEN;
            }
            $refused = $this->result->record($row);
            if ($refused !== null) {
                return $refused;
            }
            $row->forceFill(['status' => AssemblyVote::CLOSED, 'closed_at' => CarbonImmutable::now('UTC'), 'closed_by' => $admin->id])->save();
            MemberAdminLog::write(MemberAdminLog::VOTE_CLOSED, $admin->id, null, null, 'vote:'.$row->id);

            return null;
        });
    }

    /** Cancels a draft or an open vote: its voters, ballots and left-out members are deleted and nothing is counted. The candidates stay. */
    public function cancel(Assembly $assembly, AssemblyVote $vote, User $admin): ?string
    {
        return $this->inSession($assembly, $vote, function (Assembly $locked, AssemblyVote $row) use ($admin): ?string {
            if (! in_array($row->status, [AssemblyVote::DRAFT, AssemblyVote::OPEN], true)) {
                return self::CANNOT_CANCEL;
            }
            AssemblyBallot::query()->where('vote_id', $row->id)->delete();
            AssemblyVoter::query()->where('vote_id', $row->id)->delete();
            AssemblyVoteExclusion::query()->where('vote_id', $row->id)->delete();
            $row->forceFill(['status' => AssemblyVote::CANCELED])->save();
            MemberAdminLog::write(MemberAdminLog::VOTE_CANCELED, $admin->id, null, null, 'vote:'.$row->id);

            return null;
        });
    }

    /**
     * "N of M have voted": N is the number of members who voted, M the members entitled to vote now. Numbers only, never a name,
     * never a count per answer or candidate. Who voted and then left still counts in M (R1-86): otherwise "2 of 2 have voted"
     * could stand there while a member in the room has not voted yet.
     *
     * @return array{voted: int, entitled: int}
     */
    public function progress(AssemblyVote $vote): array
    {
        $voted = AssemblyVoter::query()->where('vote_id', $vote->id)->count();
        $stillToVote = $this->eligibility->entitled($vote)
            ->whereNotIn('id', AssemblyVoter::query()->where('vote_id', $vote->id)->select('user_id'))->count();

        return ['voted' => $voted, 'entitled' => $voted + $stillToVote];
    }

    /** M alone, for a draft: the members who would be entitled to vote if it opened now. */
    public function entitled(AssemblyVote $vote): int
    {
        return $this->eligibility->entitled($vote)->count();
    }

    /**
     * Everything that must hold at the moment of opening, read inside the locks.
     */
    private function problem(Assembly $assembly, AssemblyVote $vote): ?string
    {
        if (trim((string) $vote->title) === '') {
            return self::NO_WORDING;
        }
        $topic = VoteTopic::tryFrom((string) $vote->topic);
        if ($topic === null) {
            return self::NO_WORDING;
        }
        if (! $topic->namedBy($assembly)) {
            return VoteTopic::NOT_NAMED;
        }
        if ($vote->kind === AssemblyVote::QUESTION && $topic->needsSubject()) {
            if ($vote->subject_user_id === null) {
                return self::NO_SUBJECT;
            }

            return $topic->subjectError((int) $vote->subject_user_id);
        }
        if ($vote->kind !== AssemblyVote::ELECTION) {
            return null;
        }
        $candidates = AssemblyCandidate::query()->where('vote_id', $vote->id)->orderBy('position')->orderBy('id')->get();
        if ($candidates->isEmpty()) {
            return self::NO_CANDIDATES;
        }
        foreach ($candidates as $candidate) {
            $member = $candidate->user_id === null ? null : User::query()->find($candidate->user_id);
            if ($member === null || ! MembershipKind::mayVote($member) || $member->membership_ended_at !== null) {
                return $candidate->name.' can no longer be elected. Remove the name first.';
            }
        }

        return null;
    }

    /**
     * @param  \Closure(Assembly, AssemblyVote): ?string  $change
     */
    private function inSession(Assembly $assembly, AssemblyVote $vote, \Closure $change): ?string
    {
        return DB::transaction(function () use ($assembly, $vote, $change): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::OPEN) {
                return self::NOT_IN_SESSION;
            }
            $row = AssemblyVote::query()->lockForUpdate()->where('assembly_id', $locked->id)->find($vote->id);
            if ($row === null) {
                return VoteSetup::GONE;
            }

            return $change($locked, $row);
        });
    }
}
