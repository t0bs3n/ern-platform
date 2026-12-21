<?php

namespace App\Assembly;

use App\Members\MailingRecipients;
use App\Members\MembershipKind;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use Illuminate\Support\Facades\Log;

/**
 * Counts a vote at the moment it closes and writes the result into the vote and its candidates (R8-14). `VoteControl::close()` calls
 * it inside its transaction, with the assembly row and then the vote row locked, so no ballot can arrive while it counts.
 *
 * It names the voter table because it compares the number of voters with the number of ballots, and it asks `Tally` (grouped counts, never a
 * single ballot). It refuses, and writes nothing, when the numbers do not add up: voters and ballots differ, or a ballot holds an answer or a
 * name that does not belong to the vote. The warning holds the vote id and no number. Choices are never logged.
 */
class VoteResult
{
    public function __construct(private readonly Tally $tally, private readonly Eligibility $eligibility) {}

    /** Answers `null` after writing the counts, or the words of the refusal. */
    public function record(AssemblyVote $vote): ?string
    {
        $tally = $this->tally->forVote($vote);
        $voters = AssemblyVoter::query()->where('vote_id', $vote->id)->count();
        if (! self::addsUp($tally, $voters)) {
            Log::warning('Vote counts did not match.', ['vote' => $vote->id]);

            return AssemblyVote::MISMATCH;
        }

        $values = [
            'present_count' => $this->presentCount($vote),
            'ballots_count' => (int) $tally['ballots'],
        ];
        if ($vote->isElection()) {
            $values += ['empty_count' => (int) $tally['empty'], 'passed' => null];
            $result = Outcome::election($tally, (int) $vote->places);
            foreach (AssemblyCandidate::query()->where('vote_id', $vote->id)->get() as $candidate) {
                $line = $result[$candidate->id] ?? ['votes' => 0, 'rank' => null, 'outcome' => AssemblyCandidate::NOT_ELECTED];
                $candidate->forceFill($line)->save();
            }
        } else {
            $passed = Outcome::question($tally, (string) $vote->majority)['passed'];
            $values += [
                'yes_count' => (int) $tally['yes'], 'no_count' => (int) $tally['no'], 'abstain_count' => (int) $tally['abstain'],
                'passed' => $passed,
            ];
            if ($vote->isUnopposed()) {
                $line = Outcome::unopposed($passed, (int) $tally['yes']);
                foreach (AssemblyCandidate::query()->where('vote_id', $vote->id)->get() as $candidate) {
                    $candidate->forceFill($line)->save();
                }
            }
        }
        if ($vote->topic === VoteTopic::Dissolution->value) {
            $values += $this->memberCounts($vote);
        }
        $vote->forceFill($values);

        return null;
    }

    /**
     * R8-38, dissolution only: the members present and the members of ERN at the moment of closing, all and ordinary (statutes § 14).
     * Present: on the attendance list now (not left, not removed) and a current member. Members of ERN: `MailingRecipients::query()`, the
     * rule of the e-mail to all members (approved, membership not ended, no request to end it). The kind is read from the account.
     * Ids and numbers only. Nothing recounts them later.
     *
     * @return array<string, int>
     */
    private function memberCounts(AssemblyVote $vote): array
    {
        $members = (new MailingRecipients)->query();
        $present = (clone $members)->whereIn('id', AssemblyAttendance::query()->present()->where('assembly_id', $vote->assembly_id)->select('user_id'));
        $ordinary = MembershipKind::Ordinary->value;

        return [
            'present_all_count' => $present->count(),
            'present_ordinary_count' => (clone $present)->where('membership_kind', $ordinary)->count(),
            'members_count' => $members->count(),
            'ordinary_members_count' => (clone $members)->where('membership_kind', $ordinary)->count(),
        ];
    }

    /**
     * Ordinary members present and entitled at the moment of closing, plus members who have a voter row in this vote and are not among
     * them (they voted and then left, or their membership changed). Only ids are counted, never a choice (Tobi, 9 December 2026: "count them").
     */
    private function presentCount(AssemblyVote $vote): int
    {
        $entitled = $this->eligibility->entitled($vote);
        $others = AssemblyVoter::query()->where('vote_id', $vote->id)->whereNotIn('user_id', (clone $entitled)->select('id'))->count();

        return $entitled->count() + $others;
    }

    /**
     * Does the tally agree with itself and with the number of voters? Used when closing and again when confirming.
     *
     * @param  array<string, mixed>  $tally
     */
    public static function addsUp(array $tally, int $voters): bool
    {
        return (int) $tally['unknown'] === 0 && (int) $tally['ballots'] === $voters;
    }
}
