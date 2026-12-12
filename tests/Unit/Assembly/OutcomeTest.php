<?php

namespace Tests\Unit\Assembly;

use App\Assembly\Outcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R8-14: the counting rules of the statutes, with no database. Every row of the plan's tables. */
class OutcomeTest extends TestCase
{
    /** @return array<string, array{string, int, int, int, bool}> majority, yes, no, abstain, passed */
    public static function questions(): array
    {
        return [
            'simple, exactly half is not passed' => ['simple', 5, 5, 3, false],
            'simple, 6 of 11 passes' => ['simple', 6, 5, 0, true],
            'simple, abstentions are ignored' => ['simple', 3, 2, 20, true],
            'simple, only abstentions: no votes cast' => ['simple', 0, 0, 7, false],
            'simple, nobody voted' => ['simple', 0, 0, 0, false],
            'three quarters, exactly 75 percent passes' => ['three_quarters', 15, 5, 4, true],
            'three quarters, 73.7 percent fails' => ['three_quarters', 14, 5, 0, false],
            'three quarters, 3 of 4 passes' => ['three_quarters', 3, 1, 9, true],
            'three quarters, 2 of 3 fails' => ['three_quarters', 2, 1, 0, false],
            'three quarters, no votes cast' => ['three_quarters', 0, 0, 5, false],
            'simple, all yes' => ['simple', 1, 0, 0, true],
            'simple, all no' => ['simple', 0, 1, 0, false],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_majority_rules(string $majority, int $yes, int $no, int $abstain, bool $passed): void
    {
        $result = Outcome::question(['yes' => $yes, 'no' => $no, 'abstain' => $abstain, 'ballots' => $yes + $no + $abstain, 'unknown' => 0], $majority);

        $this->assertSame($passed, $result['passed']);
        $this->assertSame($yes + $no, $result['cast']);
    }

    public function test_simple_majority_exactly_half_is_not_passed(): void
    {
        $this->assertFalse(Outcome::question(['yes' => 5, 'no' => 5], 'simple')['passed']);
    }

    public function test_simple_majority_ignores_abstentions(): void
    {
        $this->assertTrue(Outcome::question(['yes' => 3, 'no' => 2, 'abstain' => 20], 'simple')['passed']);
    }

    public function test_no_votes_cast_is_not_passed(): void
    {
        $this->assertFalse(Outcome::question(['yes' => 0, 'no' => 0, 'abstain' => 7], 'simple')['passed']);
        $this->assertFalse(Outcome::question(['yes' => 0, 'no' => 0, 'abstain' => 0], 'three_quarters')['passed']);
    }

    public function test_three_quarters_exactly_passes(): void
    {
        $this->assertTrue(Outcome::question(['yes' => 15, 'no' => 5], 'three_quarters')['passed']);
    }

    public function test_three_quarters_just_below_fails(): void
    {
        $this->assertFalse(Outcome::question(['yes' => 14, 'no' => 5], 'three_quarters')['passed']);
    }

    /** @param  list<int>  $votes  votes of candidates 1, 2, 3 ... */
    private function election(array $votes, int $places): array
    {
        $tally = ['votes' => array_combine(range(1, count($votes)), $votes), 'empty' => 0, 'ballots' => 0, 'unknown' => 0];

        return Outcome::election($tally, $places);
    }

    /** @return list<array{int|null, string}> rank and outcome per candidate, in the order given */
    private function lines(array $result): array
    {
        return array_values(array_map(fn ($line) => [$line['rank'], $line['outcome']], $result));
    }

    public function test_election_clear_ranks(): void
    {
        $this->assertSame([[1, 'elected'], [2, 'elected'], [3, 'not_elected']], $this->lines($this->election([9, 5, 1], 2)));
    }

    public function test_election_tie_at_the_last_place_elects_none_of_them(): void
    {
        // Two places, 10, 7, 7, 2: the first is elected, the two with 7 tie for one place, the last is not elected.
        $this->assertSame([[1, 'elected'], [2, 'tie'], [2, 'tie'], [4, 'not_elected']], $this->lines($this->election([10, 7, 7, 2], 2)));
    }

    public function test_election_tie_inside_the_places_keeps_the_shared_rank(): void
    {
        // Three places: both with 7 fit, so both are elected and share rank 2.
        $this->assertSame([[1, 'elected'], [2, 'elected'], [2, 'elected'], [4, 'not_elected']], $this->lines($this->election([10, 7, 7, 2], 3)));
    }

    public function test_election_all_tied_elects_nobody(): void
    {
        $this->assertSame([[1, 'tie'], [1, 'tie'], [1, 'tie']], $this->lines($this->election([4, 4, 4], 2)));
        $this->assertSame([[1, 'tie'], [1, 'tie']], $this->lines($this->election([6, 6], 1)));
    }

    public function test_candidate_without_votes_is_not_elected_and_has_no_rank(): void
    {
        $this->assertSame([[1, 'elected'], [null, 'not_elected'], [null, 'not_elected']], $this->lines($this->election([5, 0, 0], 3)));
    }

    public function test_fewer_candidates_with_votes_than_places(): void
    {
        $this->assertSame([[1, 'elected'], [2, 'elected'], [null, 'not_elected']], $this->lines($this->election([4, 2, 0], 5)));
    }

    public function test_no_ballots_elect_nobody(): void
    {
        $this->assertSame([[null, 'not_elected'], [null, 'not_elected']], $this->lines($this->election([0, 0], 2)));
    }

    public function test_whole_board_of_nine(): void
    {
        $result = $this->election([20, 18, 15, 15, 12, 11, 9, 9, 8, 8, 3], 9);

        $this->assertSame([
            [1, 'elected'], [2, 'elected'], [3, 'elected'], [3, 'elected'], [5, 'elected'], [6, 'elected'], [7, 'elected'], [7, 'elected'],
            [9, 'tie'], [9, 'tie'], [11, 'not_elected'],
        ], $this->lines($result));
        $this->assertSame(20, $result[1]['votes']);
    }

    public function test_the_result_holds_every_candidate_of_the_tally(): void
    {
        $this->assertSame([1, 2, 3], array_keys($this->election([3, 2, 0], 2)));
    }

    public function test_unopposed_passed_elects_rank_one(): void
    {
        $this->assertSame(['votes' => 5, 'rank' => 1, 'outcome' => 'elected'], Outcome::unopposed(true, 5));
    }

    public function test_unopposed_equal_yes_and_no_elects_nobody(): void
    {
        $passed = Outcome::question(['yes' => 4, 'no' => 4, 'abstain' => 0], 'simple')['passed'];

        $this->assertSame(['votes' => 4, 'rank' => null, 'outcome' => 'not_elected'], Outcome::unopposed($passed, 4));
    }

    public function test_unopposed_only_abstentions_elects_nobody(): void
    {
        $passed = Outcome::question(['yes' => 0, 'no' => 0, 'abstain' => 6], 'simple')['passed'];

        $this->assertSame(['votes' => 0, 'rank' => null, 'outcome' => 'not_elected'], Outcome::unopposed($passed, 0));
    }

    public function test_unopposed_no_ballots_elects_nobody(): void
    {
        $passed = Outcome::question(['yes' => 0, 'no' => 0, 'abstain' => 0], 'simple')['passed'];

        $this->assertSame('not_elected', Outcome::unopposed($passed, 0)['outcome']);
    }
}
