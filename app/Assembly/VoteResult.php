<?php

namespace App\Assembly;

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
        $vote->forceFill($values);

        return null;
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
