<?php

namespace Tests\Unit\Assembly;

use App\Assembly\BoardUpdate;
use PHPUnit\Framework\TestCase;

/** R8-20: the order and the roles of the new board, with no database. Invented ids only. */
class BoardOrderTest extends TestCase
{
    /** @return list<array{rank: int, id: int}> */
    private function items(int ...$ranks): array
    {
        $items = [];
        foreach ($ranks as $i => $rank) {
            $items[] = ['rank' => $rank, 'id' => 100 + $i];
        }

        return $items;
    }

    /** @param list<array{position: int, role: string, item: array<string, mixed>}> $lines */
    private function summary(array $lines): array
    {
        return array_map(fn (array $line) => $line['position'].':'.$line['role'].':'.$line['item']['id'], $lines);
    }

    public function test_whole_board_orders_by_rank_with_chair_titles(): void
    {
        // Listed out of order on purpose: rank decides.
        $lines = BoardUpdate::order(['whole' => [['rank' => 3, 'id' => 7], ['rank' => 1, 'id' => 9], ['rank' => 2, 'id' => 8]]]);

        $this->assertSame(['1:1st Chair:9', '2:2nd Chair:8', '3:Deputy 1:7'], $this->summary($lines));
    }

    public function test_separate_elections_put_chairs_first_then_deputies_by_rank(): void
    {
        $lines = BoardUpdate::order([
            'deputies' => [['rank' => 2, 'id' => 4], ['rank' => 1, 'id' => 3]],
            'chair2' => [['rank' => 1, 'id' => 2]],
            'chair1' => [['rank' => 1, 'id' => 1]],
        ]);

        $this->assertSame(['1:1st Chair:1', '2:2nd Chair:2', '3:Deputy 1:3', '4:Deputy 2:4'], $this->summary($lines));
    }

    public function test_deputies_numbered_one_to_seven(): void
    {
        $lines = BoardUpdate::order(['whole' => $this->items(1, 2, 3, 4, 5, 6, 7, 8, 9)]);

        $this->assertCount(9, $lines);
        $this->assertSame('Deputy 1', $lines[2]['role']);
        $this->assertSame('Deputy 7', $lines[8]['role']);
        $this->assertSame(9, $lines[8]['position']);

        $separate = BoardUpdate::order(['chair1' => $this->items(1), 'chair2' => $this->items(1), 'deputies' => $this->items(1, 2, 3, 4, 5, 6, 7)]);
        $this->assertSame('Deputy 7', $separate[8]['role']);
    }

    public function test_board_of_two_has_no_deputies(): void
    {
        $lines = BoardUpdate::order(['whole' => $this->items(1, 2)]);

        $this->assertSame(['1:1st Chair:100', '2:2nd Chair:101'], $this->summary($lines));
        $this->assertSame([], BoardUpdate::order([]));
    }

    public function test_names_are_joined_in_plain_words(): void
    {
        $this->assertSame('A', BoardUpdate::names(['A']));
        $this->assertSame('A and B', BoardUpdate::names(['A', 'B']));
        $this->assertSame('A, B and C', BoardUpdate::names(['A', 'B', 'C']));
    }
}
