<?php

namespace App\Assembly;

use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;

/**
 * The counts of one vote (R8-11): grouped counts only, never a single ballot and never a ballot id. `VoteResult` (closing) and `Confirm` call it. No open page may call it: while a vote is open nobody sees counts per answer or candidate (DATA_MODEL point 6).
 */
class Tally
{
    /**
     * A question: `['yes' => n, 'no' => n, 'abstain' => n, 'ballots' => n, 'unknown' => n]`. An election: `['votes' => [candidate id => n, ...],
     * 'empty' => n, 'ballots' => n, 'unknown' => n]` with every candidate of the vote in it (0 when nobody chose it). `unknown` counts
     * the answers outside yes, no and abstain, or the names that are no candidate of this vote: it is 0 unless the data is damaged,
     * and closing refuses then.
     *
     * @return array<string, mixed>
     */
    public function forVote(AssemblyVote $vote): array
    {
        return $vote->kind === AssemblyVote::ELECTION ? $this->election($vote) : $this->question($vote);
    }

    /** @return array{yes: int, no: int, abstain: int, ballots: int, unknown: int} */
    private function question(AssemblyVote $vote): array
    {
        $counts = ['yes' => 0, 'no' => 0, 'abstain' => 0];
        $ballots = 0;
        $unknown = 0;
        $rows = AssemblyBallot::query()->where('vote_id', $vote->id)->selectRaw('answer, count(*) as total')->groupBy('answer')->get();
        foreach ($rows as $row) {
            $ballots += (int) $row->getAttribute('total');
            if (array_key_exists((string) $row->answer, $counts)) {
                $counts[$row->answer] += (int) $row->getAttribute('total');
            } else {
                $unknown += (int) $row->getAttribute('total');
            }
        }

        return $counts + ['ballots' => $ballots, 'unknown' => $unknown];
    }

    /** @return array{votes: array<int, int>, empty: int, ballots: int, unknown: int} */
    private function election(AssemblyVote $vote): array
    {
        $votes = array_fill_keys(AssemblyCandidate::query()->where('vote_id', $vote->id)->pluck('id')->map(fn ($id) => (int) $id)->all(), 0);
        $empty = 0;
        $ballots = 0;
        $unknown = 0;
        $rows = AssemblyBallot::query()->where('vote_id', $vote->id)->selectRaw('choices, count(*) as total')->groupBy('choices')->get();
        foreach ($rows as $row) {
            $total = (int) $row->getAttribute('total');
            $ballots += $total;
            $choices = (string) $row->choices;
            if ($choices === '') {
                $empty += $total;

                continue;
            }
            foreach (explode(',', $choices) as $id) {
                if (array_key_exists((int) $id, $votes)) {
                    $votes[(int) $id] += $total;
                } else {
                    $unknown += $total;
                }
            }
        }

        return ['votes' => $votes, 'empty' => $empty, 'ballots' => $ballots, 'unknown' => $unknown];
    }
}
