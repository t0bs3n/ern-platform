<?php

namespace Tests\Unit\Assembly;

use App\Assembly\BoardUpdate;
use PHPUnit\Framework\TestCase;

/** R8-20: the order and the roles of the new board, with no database. Invented ids only. */
class BoardOrderTest extends TestCase
{
    /**
     * Items of the whole-board election: the person (user) numbered 1, 2, 3 ... has the rank given, in the order given.
     *
     * @return list<array{rank: int, id: int, user: int}>
     */
    private function items(int ...$ranks): array
    {
        $items = [];
        foreach ($ranks as $i => $rank) {
            $items[] = ['rank' => $rank, 'id' => 100 + $i, 'user' => $i + 1];
        }

        return $items;
    }

    /** The chair row of an election of its own: the same account as the person numbered `$user` in `items()`. */
    private function chair(int $user, int $id): array
    {
        return ['rank' => 1, 'id' => $id, 'user' => $user];
    }

    /** @param list<array{position: int, role: string, item: array<string, mixed>}> $lines */
    private function summary(array $lines): array
    {
        return array_map(fn (array $line) => $line['position'].':'.$line['role'].':'.$line['item']['user'], $lines);
    }

    public function test_chairs_ranked_first_and_third_leave_deputies_from_ranks_two_four_five(): void
    {
        $whole = $this->items(1, 2, 3, 4, 5);

        $lines = BoardUpdate::order($whole, [$this->chair(1, 900)], [$this->chair(3, 901)]);

        $this->assertSame(['1:1st Chair:1', '2:2nd Chair:3', '3:Deputy 1:2', '4:Deputy 2:4', '5:Deputy 3:5'], $this->summary($lines));
        // The chairs come from their own elections, the deputies from the whole-board election.
        $this->assertSame([900, 901, 101, 103, 104], array_map(fn (array $line) => $line['item']['id'], $lines));
    }

    public function test_chairs_ranked_fourth_and_fifth_leave_deputies_from_ranks_one_two_three(): void
    {
        $lines = BoardUpdate::order($this->items(1, 2, 3, 4, 5), [$this->chair(4, 900)], [$this->chair(5, 901)]);

        $this->assertSame(['1:1st Chair:4', '2:2nd Chair:5', '3:Deputy 1:1', '4:Deputy 2:2', '5:Deputy 3:3'], $this->summary($lines));
    }

    public function test_two_elected_who_are_both_chairs_have_no_deputies(): void
    {
        $lines = BoardUpdate::order($this->items(1, 2), [$this->chair(2, 900)], [$this->chair(1, 901)]);

        $this->assertSame(['1:1st Chair:2', '2:2nd Chair:1'], $this->summary($lines));
        $this->assertSame([], BoardUpdate::deputies($this->items(1, 2), [$this->chair(2, 900)], [$this->chair(1, 901)]));
        $this->assertSame([], BoardUpdate::order([], [], []));
    }

    public function test_nine_elected_give_deputy_seven_at_position_nine(): void
    {
        $lines = BoardUpdate::order($this->items(1, 2, 3, 4, 5, 6, 7, 8, 9), [$this->chair(1, 900)], [$this->chair(2, 901)]);

        $this->assertCount(9, $lines);
        $this->assertSame('Deputy 1', $lines[2]['role']);
        $this->assertSame('Deputy 7', $lines[8]['role']);
        $this->assertSame(9, $lines[8]['position']);
    }

    public function test_deputies_go_by_rank_then_id_whatever_the_input_order(): void
    {
        // Listed out of order on purpose; users 3 and 4 share rank 2 and are told apart by id.
        $whole = [
            ['rank' => 3, 'id' => 7, 'user' => 5], ['rank' => 2, 'id' => 9, 'user' => 4], ['rank' => 1, 'id' => 5, 'user' => 1],
            ['rank' => 2, 'id' => 8, 'user' => 3], ['rank' => 1, 'id' => 6, 'user' => 2],
        ];

        $lines = BoardUpdate::order($whole, [$this->chair(1, 900)], [$this->chair(2, 901)]);

        $this->assertSame(['1:1st Chair:1', '2:2nd Chair:2', '3:Deputy 1:3', '4:Deputy 2:4', '5:Deputy 3:5'], $this->summary($lines));
    }

    public function test_names_are_joined_in_plain_words(): void
    {
        $this->assertSame('A', BoardUpdate::names(['A']));
        $this->assertSame('A and B', BoardUpdate::names(['A', 'B']));
        $this->assertSame('A, B and C', BoardUpdate::names(['A', 'B', 'C']));
    }
}
