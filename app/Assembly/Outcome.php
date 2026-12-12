<?php

namespace App\Assembly;

use App\Models\AssemblyCandidate;

/**
 * The counting rules of the statutes (§ 15 (3), (5)) as pure functions: no database, no table name, integers only (R8-14).
 *
 * Questions: votes cast are yes plus no. Abstentions are not cast. No votes cast means not passed. A simple majority needs more than half
 * of the votes cast (exactly half is not enough); three quarters needs at least three quarters of them (`yes * 4 >= cast * 3`).
 *
 * Elections: the candidates with the most votes win, at most `places` of them, and only with at least one vote. Equal votes share a rank
 * (1, 2, 2, 4). A candidate with no vote has no rank. When equal votes at the last place would fill more places than are left, the
 * tied candidates are marked "Tie" and none of them is elected: the assembly votes again between them.
 */
final class Outcome
{
    /**
     * @param  array<string, mixed>  $tally  the answer of `Tally::forVote()` for a question
     * @return array{cast: int, passed: bool}
     */
    public static function question(array $tally, string $majority): array
    {
        $yes = (int) ($tally['yes'] ?? 0);
        $no = (int) ($tally['no'] ?? 0);
        $cast = $yes + $no;
        if ($cast === 0) {
            return ['cast' => 0, 'passed' => false];
        }
        $passed = $majority === VoteTopic::THREE_QUARTERS ? $yes * 4 >= $cast * 3 : $yes * 2 > $cast;

        return ['cast' => $cast, 'passed' => $passed];
    }

    /**
     * The one candidate of an unopposed election (R8-31): elected when the question passed, with the Yes votes as the votes and rank 1.
     *
     * @return array{votes: int, rank: int|null, outcome: string}
     */
    public static function unopposed(bool $passed, int $yes): array
    {
        return $passed
            ? ['votes' => $yes, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED]
            : ['votes' => $yes, 'rank' => null, 'outcome' => AssemblyCandidate::NOT_ELECTED];
    }

    /**
     * @param  array<string, mixed>  $tally  the answer of `Tally::forVote()` for an election
     * @return array<int, array{votes: int, rank: int|null, outcome: string}> per candidate id
     */
    public static function election(array $tally, int $places): array
    {
        /** @var array<int, int> $votes */
        $votes = array_map('intval', (array) ($tally['votes'] ?? []));
        $positive = array_filter($votes, fn (int $n) => $n > 0);
        $line = null;
        if (count($positive) > $places && $places > 0) {
            $sorted = array_values($positive);
            rsort($sorted);
            $line = $sorted[$places - 1];
        }
        $above = $line === null ? 0 : count(array_filter($positive, fn (int $n) => $n > $line));
        $equal = $line === null ? 0 : count(array_filter($positive, fn (int $n) => $n === $line));
        $tied = $line !== null && $above + $equal > $places;

        $result = [];
        foreach ($votes as $id => $n) {
            if ($n <= 0) {
                $result[$id] = ['votes' => $n, 'rank' => null, 'outcome' => AssemblyCandidate::NOT_ELECTED];

                continue;
            }
            $rank = 1 + count(array_filter($positive, fn (int $other) => $other > $n));
            if ($line === null) {
                $outcome = AssemblyCandidate::ELECTED;
            } elseif ($n > $line) {
                $outcome = AssemblyCandidate::ELECTED;
            } elseif ($n === $line) {
                $outcome = $tied ? AssemblyCandidate::TIE : AssemblyCandidate::ELECTED;
            } else {
                $outcome = AssemblyCandidate::NOT_ELECTED;
            }
            $result[$id] = ['votes' => $n, 'rank' => $rank, 'outcome' => $outcome];
        }

        return $result;
    }
}
