<?php

namespace Tests\Unit;

use App\Atlas\PeopleLayout;
use PHPUnit\Framework\TestCase;

/** R9-16: the drawing of the co-authors. Everybody is a number here. */
class PeopleLayoutTest extends TestCase
{
    /** Ten groups of six who all write together, and one bridge from each group to the next. @return list<array{int, int, int}> */
    private function links(): array
    {
        $links = [];
        for ($group = 0; $group < 10; $group++) {
            for ($a = 1; $a <= 6; $a++) {
                for ($b = $a + 1; $b <= 6; $b++) {
                    $links[] = [$group * 6 + $a, $group * 6 + $b, 1 + $a % 3];
                }
            }
            if ($group < 9) {
                $links[] = [$group * 6 + 6, $group * 6 + 7, 1];
            }
        }

        return $links;
    }

    /** @return array<int, null> */
    private function nobodyPlaced(int $people = 60): array
    {
        return array_fill_keys(range(1, $people), null);
    }

    /** @param  array{float, float}  $a @param  array{float, float}  $b */
    private function between(array $a, array $b): float
    {
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    }

    /** @param  array<int, array{float, float}>  $places */
    private function assertEachHasAPlace(array $places, int $people): void
    {
        $this->assertCount($people, $places);
        $this->assertCount($people, array_unique(array_map(fn (array $place) => implode(' ', $place), $places)));
        foreach ($places as [$x, $y]) {
            $this->assertTrue(is_finite($x) && is_finite($y) && abs($x) < 5000 && abs($y) < 5000);
            $this->assertSame([round($x, 1), round($y, 1)], [$x, $y]);
        }
    }

    public function test_the_same_input_gives_the_same_places_in_any_order(): void
    {
        $first = (new PeopleLayout)->places($this->nobodyPlaced(), $this->links());
        $this->assertSame($first, (new PeopleLayout)->places($this->nobodyPlaced(), $this->links()));
        $this->assertSame($first, (new PeopleLayout)->places(array_reverse($this->nobodyPlaced(), true), $this->links()));
        $this->assertEachHasAPlace($first, 60);
    }

    public function test_people_who_write_together_stand_closer_together(): void
    {
        $places = (new PeopleLayout)->places($this->nobodyPlaced(), $this->links());
        $together = $apart = [];
        foreach (range(1, 60) as $a) {
            foreach (range($a + 1, 60) as $b) {
                if ($b > $a && $b <= 60) {
                    intdiv($a - 1, 6) === intdiv($b - 1, 6)
                        ? $together[] = $this->between($places[$a], $places[$b])
                        : $apart[] = $this->between($places[$a], $places[$b]);
                }
            }
        }
        $this->assertLessThan(0.5 * array_sum($apart) / count($apart), array_sum($together) / count($together));
    }

    public function test_the_next_night_moves_nobody_far(): void
    {
        $before = (new PeopleLayout)->places($this->nobodyPlaced(), $this->links());
        $after = (new PeopleLayout)->places($before, $this->links());
        foreach ($before as $id => $place) {
            $this->assertLessThanOrEqual(PeopleLayout::KEEP + 0.2, $this->between($place, $after[$id]));
        }
    }

    public function test_somebody_new_stands_beside_the_co_authors_and_changes_the_others_by_little(): void
    {
        $before = (new PeopleLayout)->places($this->nobodyPlaced(), $this->links());
        $after = (new PeopleLayout)->places($before + [61 => null, 62 => null, 63 => null], [...$this->links(), [1, 61, 2], [2, 61, 1], [61, 62, 1]]);
        $this->assertEachHasAPlace($after, 63);
        foreach ($before as $id => $place) {
            $this->assertLessThanOrEqual(PeopleLayout::KEEP + 0.2, $this->between($place, $after[$id]));
        }
        $width = max(array_column($before, 0)) - min(array_column($before, 0));
        foreach ([[1, 61], [2, 61], [61, 62]] as [$a, $b]) {
            $this->assertLessThan($width / 3, $this->between($after[$a], $after[$b]));
        }
    }

    /** Settled groups, and two who write together but stand 300 apart. @return array<int, array{float, float}> */
    private function twoFarApart(): array
    {
        return (new PeopleLayout)->places($this->nobodyPlaced(), $this->links()) + [98 => [-150.0, 0.5], 99 => [150.0, 0.5]];
    }

    public function test_the_limit_holds_somebody_who_is_pulled_far(): void
    {
        $before = $this->twoFarApart();
        $after = (new PeopleLayout)->places($before, [...$this->links(), [98, 99, 3]]);
        foreach ([98, 99] as $id) {
            $this->assertGreaterThan(PeopleLayout::KEEP - 1, $this->between($before[$id], $after[$id]));
            $this->assertLessThanOrEqual(PeopleLayout::KEEP + 0.2, $this->between($before[$id], $after[$id]));
        }
    }

    public function test_everybody_may_move_when_more_than_a_quarter_is_new(): void
    {
        $before = $this->twoFarApart();
        $links = [...$this->links(), [98, 99, 3]];
        // 62 are known: with 20 new ones a quarter is not reached, with 21 it is passed.
        foreach ([20 => false, 21 => true] as $new => $free) {
            $after = (new PeopleLayout)->places($before + array_fill_keys(range(101, 100 + $new), null), $links);
            $this->assertSame($free, $this->between($before[98], $after[98]) > 2 * PeopleLayout::KEEP, $new.' new');
        }
    }

    public function test_somebody_new_starts_beside_the_co_authors(): void
    {
        $stored = [1 => [100.0, 0.0], 2 => [200.0, 0.0], 3 => [-300.0, 80.0], 61 => null, 62 => null];
        $start = (new PeopleLayout(steps: 0))->places($stored, [[1, 61, 1], [2, 61, 1], [61, 62, 1]]);
        $this->assertEqualsWithDelta(10, $this->between([150.0, 0.0], $start[61]), 0.2);
        $this->assertEqualsWithDelta(10, $this->between($start[61], $start[62]), 0.2);
    }

    public function test_nobody_and_people_without_any_co_author(): void
    {
        $this->assertSame([], (new PeopleLayout)->places([], []));
        $this->assertEachHasAPlace((new PeopleLayout)->places([7 => null], []), 1);
        $this->assertEachHasAPlace((new PeopleLayout)->places($this->nobodyPlaced(), []), 60);
    }

    public function test_two_people_stored_on_one_spot_are_moved_apart(): void
    {
        $same = array_fill_keys(range(1, 30), [12.5, -3.0]);
        $this->assertEachHasAPlace((new PeopleLayout)->places($same, []), 30);
        // Also when there is no time for a single step.
        $this->assertEachHasAPlace((new PeopleLayout(seconds: 0))->places($same, []), 30);
    }

    public function test_it_stops_when_the_time_is_over_and_gives_what_it_has(): void
    {
        $started = microtime(true);
        $places = (new PeopleLayout(seconds: 1, steps: 100_000_000))->places($this->nobodyPlaced(), $this->links());
        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertEachHasAPlace($places, 60);
    }
}
