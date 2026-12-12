<?php

namespace App\Assembly;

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
use Illuminate\Support\Facades\Log;

/**
 * Confirming a result and recording that an elected candidate accepted (R8-14). Both lock the assembly row first, then the vote row
 * (the order of casting and closing), and read the statuses inside the locks. Each answers `null` or the words of the refusal.
 *
 * Confirming counts the ballots again and compares them with the numbers written at closing. Only when everything agrees it deletes the
 * vote's ballots, voters and left-out members and sets `confirmed`, in the same transaction. After that, nobody can say who voted. It names
 * the voter and ballot tables for that deletion and for nothing else; it reads them only through `Tally` and a plain count of voters.
 * The log lines hold ids only, never a choice.
 */
class Confirm
{
    public const ONLY_ELECTED = 'Only an elected candidate can accept the election.';

    /** Wording for Tobi, 9 December 2026: at confirming the vote is already closed, so it does not say "stays open". */
    public const MISMATCH = 'The counts do not match. Nothing was confirmed. Tell Tobi.';

    public const NO_RESULT = 'This vote has no result yet.';

    public function __construct(private readonly Tally $tally) {}

    public function confirm(Assembly $assembly, AssemblyVote $vote, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $vote, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::OPEN) {
                return VoteControl::NOT_IN_SESSION;
            }
            $row = AssemblyVote::query()->lockForUpdate()->where('assembly_id', $locked->id)->find($vote->id);
            if ($row === null) {
                return VoteSetup::GONE;
            }
            if (! $row->isClosed()) {
                return AssemblyVote::NOT_CLOSED;
            }
            if (! $this->stillMatches($row)) {
                Log::warning('Vote counts did not match.', ['vote' => $row->id]);

                return self::MISMATCH;
            }
            AssemblyBallot::query()->where('vote_id', $row->id)->delete();
            AssemblyVoter::query()->where('vote_id', $row->id)->delete();
            AssemblyVoteExclusion::query()->where('vote_id', $row->id)->delete();
            $row->forceFill(['status' => AssemblyVote::CONFIRMED, 'confirmed_at' => CarbonImmutable::now('UTC'), 'confirmed_by' => $admin->id])->save();
            MemberAdminLog::write(MemberAdminLog::VOTE_CONFIRMED, $admin->id, null, null, 'vote:'.$row->id);

            return null;
        });
    }

    /** Ticks or unticks "Accepted the election" for one elected candidate. Works after the assembly ended, too. */
    public function accept(Assembly $assembly, AssemblyVote $vote, AssemblyCandidate $candidate, bool $accepted, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $vote, $candidate, $accepted, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status === Assembly::CANCELED) {
                return VoteSetup::GONE;
            }
            $row = AssemblyVote::query()->lockForUpdate()->where('assembly_id', $locked->id)->find($vote->id);
            if ($row === null) {
                return VoteSetup::GONE;
            }
            if (! $row->hasResult()) {
                return self::NO_RESULT;
            }
            $person = AssemblyCandidate::query()->lockForUpdate()->where('vote_id', $row->id)->find($candidate->id);
            if ($person === null || ! $person->isElected()) {
                return self::ONLY_ELECTED;
            }
            if ($accepted && $person->accepted_at === null) {
                $person->forceFill(['accepted_at' => CarbonImmutable::now('UTC')])->save();
                MemberAdminLog::write(MemberAdminLog::ACCEPTANCE_SET, $admin->id, null, null, 'vote:'.$row->id.' candidate:'.$person->id);
            } elseif (! $accepted && $person->accepted_at !== null) {
                $person->forceFill(['accepted_at' => null])->save();
                MemberAdminLog::write(MemberAdminLog::ACCEPTANCE_REMOVED, $admin->id, null, null, 'vote:'.$row->id.' candidate:'.$person->id);
            }

            return null;
        });
    }

    /** The ballots counted now must equal what closing wrote, and the voters must equal the ballots. */
    private function stillMatches(AssemblyVote $vote): bool
    {
        $tally = $this->tally->forVote($vote);
        $voters = AssemblyVoter::query()->where('vote_id', $vote->id)->count();
        if (! VoteResult::addsUp($tally, $voters) || (int) $tally['ballots'] !== (int) $vote->ballots_count) {
            return false;
        }
        if ($vote->isElection()) {
            if ((int) $tally['empty'] !== (int) $vote->empty_count) {
                return false;
            }
            foreach (AssemblyCandidate::query()->where('vote_id', $vote->id)->get() as $candidate) {
                if ((int) ($tally['votes'][$candidate->id] ?? 0) !== (int) $candidate->votes) {
                    return false;
                }
            }

            return true;
        }

        if ((int) $tally['yes'] !== (int) $vote->yes_count || (int) $tally['no'] !== (int) $vote->no_count
            || (int) $tally['abstain'] !== (int) $vote->abstain_count) {
            return false;
        }
        if ($vote->isUnopposed()) {
            // The candidate's line was written from the Yes count at closing (R8-31).
            foreach (AssemblyCandidate::query()->where('vote_id', $vote->id)->get() as $candidate) {
                if ((int) $candidate->votes !== (int) $vote->yes_count) {
                    return false;
                }
                if ($candidate->outcome !== ($vote->passed ? AssemblyCandidate::ELECTED : AssemblyCandidate::NOT_ELECTED)) {
                    return false;
                }
            }
        }

        return true;
    }
}
