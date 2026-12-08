<?php

namespace Tests\Unit\Teaching;

use App\Teaching\Chapters;
use App\Teaching\TeachingInputException;
use PHPUnit\Framework\TestCase;

/** R3-04: the chapters of a recording. */
class ChaptersTest extends TestCase
{
    private function fails(string $text, ?int $minutes, string $message): void
    {
        try {
            Chapters::parse($text, $minutes);
            $this->fail('Expected a refusal.');
        } catch (TeachingInputException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_valid_chapters_become_seconds_and_titles(): void
    {
        $this->assertSame([[0, 'Introduction'], [570, 'Laboratory and field'], [3599, 'Last']], Chapters::parse("0:00 Introduction\n9:30   Laboratory and field\n59:59 Last", 60));
        $this->assertSame([], Chapters::parse('', null));
        $this->assertSame([], Chapters::parse(" \n ", null));
    }

    public function test_hours_and_long_minutes(): void
    {
        $this->assertSame([[3600 + 125, 'Hours'], [75 * 60 + 30, 'Late']], Chapters::parse("1:02:05 Hours\n75:30 Late", 120));
    }

    public function test_blank_lines_are_skipped_but_counted(): void
    {
        $this->assertSame([[0, 'A'], [60, 'B']], Chapters::parse("0:00 A\n\n\n1:00 B\n", 10));
        $this->fails("0:00 A\n\nnot a chapter", 10, 'Line 3: write a time and a title, for example 9:30 Laboratory and field.');
    }

    public function test_bad_line_names_its_number(): void
    {
        $this->fails("0:00 A\n1:00 B\nB without time", 10, 'Line 3: write a time and a title, for example 9:30 Laboratory and field.');
        $this->fails("0:00\n", 10, 'Line 1: write a time and a title, for example 9:30 Laboratory and field.');
        $this->fails("0:00 \u{200B}\u{202E}", 10, 'Line 1: write a time and a title, for example 9:30 Laboratory and field.');
    }

    public function test_seconds_over_59_refused(): void
    {
        $this->fails('0:75 Title', 10, 'Line 1: write a time and a title, for example 9:30 Laboratory and field.');
        $this->fails('1:60:00 Title', 200, 'Line 1: write a time and a title, for example 9:30 Laboratory and field.');
    }

    public function test_times_must_go_up(): void
    {
        $this->fails("5:00 A\n1:00 B", 10, 'Line 2: the times must go up from line to line.');
    }

    public function test_equal_times_refused(): void
    {
        $this->fails("5:00 A\n5:00 B", 10, 'Line 2: the times must go up from line to line.');
    }

    public function test_time_at_the_end_is_refused_one_second_before_is_fine(): void
    {
        $this->assertSame([[599, 'Almost']], Chapters::parse('9:59 Almost', 10));
        $this->fails('10:00 End', 10, 'Line 1: this time is after the end of the recording.');
    }

    public function test_more_than_30_refused(): void
    {
        $lines = [];
        foreach (range(0, 29) as $i) {
            $lines[] = $i.':00 Chapter';
        }
        $this->assertCount(30, Chapters::parse(implode("\n", $lines), 60));

        $lines[] = '30:00 One too many';
        $this->fails(implode("\n", $lines), 60, 'At most 30 chapters.');
    }

    public function test_title_over_80_refused(): void
    {
        $this->assertCount(1, Chapters::parse('0:00 '.str_repeat('a', 80), 10));
        $this->fails('0:00 '.str_repeat('a', 81), 10, 'Line 1: the title is too long. At most 80 characters.');
    }

    public function test_chapters_need_a_length(): void
    {
        $this->fails('0:00 A', null, 'Enter the length in minutes first.');
        $this->fails('0:00 A', 0, 'Enter the length in minutes first.');
    }

    public function test_format_round_trips(): void
    {
        $chapters = [[0, 'Introduction'], [570, 'Laboratory and field'], [3725, 'Hours']];

        $this->assertSame("0:00 Introduction\n9:30 Laboratory and field\n1:02:05 Hours", Chapters::format($chapters));
        $this->assertSame($chapters, Chapters::parse(Chapters::format($chapters), 120));
        $this->assertSame('', Chapters::format(null));
        $this->assertSame('', Chapters::format('x'));
    }

    public function test_is_valid_stored(): void
    {
        $this->assertTrue(Chapters::isValidStored(null, null));
        $this->assertTrue(Chapters::isValidStored([], null));
        $this->assertTrue(Chapters::isValidStored([[0, 'A'], [60, 'B']], 2));
        $this->assertFalse(Chapters::isValidStored([[0, 'A']], null));
        $this->assertFalse(Chapters::isValidStored([[120, 'A']], 2));
        $this->assertFalse(Chapters::isValidStored([[60, 'A'], [30, 'B']], 10));
        $this->assertFalse(Chapters::isValidStored([[0, '']], 10));
        $this->assertFalse(Chapters::isValidStored([[0, str_repeat('a', 81)]], 10));
        $this->assertFalse(Chapters::isValidStored([['0', 'A']], 10));
        $this->assertFalse(Chapters::isValidStored('x', 10));
        $this->assertFalse(Chapters::isValidStored(['a' => [0, 'A']], 10));
        $this->assertFalse(Chapters::isValidStored(array_fill(0, 31, [0, 'A']), 100));
    }
}
