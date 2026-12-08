<?php

namespace Tests\Unit\Teaching;

use App\Teaching\Lines;
use PHPUnit\Framework\TestCase;

/** R3-01: the line fields of a teaching unit. */
class LinesTest extends TestCase
{
    public function test_split_handles_all_line_endings_trims_and_drops_empty_lines(): void
    {
        $this->assertSame(['a', 'b', 'c', 'd'], Lines::split("a\r\n  b \r\r\n\n c\nd\n"));
        $this->assertSame([], Lines::split(null));
        $this->assertSame([], Lines::split(" \n\r\n "));
    }

    public function test_join_gives_one_item_per_line(): void
    {
        $this->assertSame("a\nb", Lines::join([' a ', '', 'b']));
    }

    public function test_fits_allows_10_lines_of_300_characters(): void
    {
        $this->assertTrue(Lines::fits(array_fill(0, 10, str_repeat('x', 300))));
        $this->assertTrue(Lines::fits([]));
    }

    public function test_fits_refuses_11_lines_or_301_characters(): void
    {
        $this->assertFalse(Lines::fits(array_fill(0, 11, 'x')));
        $this->assertFalse(Lines::fits([str_repeat('x', 301)]));
        $this->assertTrue(Lines::fits([str_repeat("\u{00FC}", 300)]));
        $this->assertFalse(Lines::fits([str_repeat("\u{00FC}", 301)]));
    }

    public function test_fits_with_a_smaller_line_limit(): void
    {
        $this->assertTrue(Lines::fits(array_fill(0, 5, 'x'), 5));
        $this->assertFalse(Lines::fits(array_fill(0, 6, 'x'), 5));
        // Empty lines do not count, and the length limit stays 300.
        $this->assertTrue(Lines::fits(['a', '', ' ', 'b'], 2));
        $this->assertFalse(Lines::fits([str_repeat('x', 301)], 5));
        // Without the second argument the limit is still 10.
        $this->assertTrue(Lines::fits(array_fill(0, 10, 'x')));
        $this->assertFalse(Lines::fits(array_fill(0, 11, 'x')));
    }
}
