<?php

namespace Tests\Unit\Conference;

use App\Conference\AbstractLists;
use PHPUnit\Framework\TestCase;

/** R4-03: the helpers of the stored lists. */
class AbstractListsTest extends TestCase
{
    public function test_sections_are_trimmed_and_rows_without_text_dropped(): void
    {
        $rows = [
            ['heading' => '  Intro  ', 'text' => "  One\r\nTwo  "],
            ['heading' => 'Only a heading', 'text' => '   '],
            ['heading' => 'Methods', 'text' => "A\n\n\n\nB"],
            'not a row',
        ];

        $this->assertSame([
            ['heading' => 'Intro', 'text' => "One\nTwo"],
            ['heading' => 'Methods', 'text' => "A\n\nB"],
        ], AbstractLists::sections($rows));
    }

    public function test_a_section_without_heading_joins_the_one_before_as_a_paragraph(): void
    {
        $this->assertSame(
            [['heading' => 'Intro', 'text' => "First\n\nSecond\n\nThird"]],
            AbstractLists::sections([
                ['heading' => 'Intro', 'text' => 'First'],
                ['heading' => '', 'text' => 'Second'],
                ['heading' => '  ', 'text' => 'Third'],
            ]),
        );
    }

    public function test_a_first_section_without_heading_is_kept(): void
    {
        $this->assertSame(
            [['heading' => '', 'text' => 'Opening'], ['heading' => 'Methods', 'text' => 'Text']],
            AbstractLists::sections([['heading' => '', 'text' => 'Opening'], ['heading' => 'Methods', 'text' => 'Text']]),
        );
    }

    public function test_section_limits_at_10_120_and_6000_and_one_over(): void
    {
        $row = fn (int $heading = 5, int $text = 5) => ['heading' => str_repeat('h', $heading), 'text' => str_repeat('t', $text)];

        $this->assertTrue(AbstractLists::sectionsFit(array_fill(0, 10, $row())));
        $this->assertFalse(AbstractLists::sectionsFit(array_fill(0, 11, $row())));
        $this->assertTrue(AbstractLists::sectionsFit([$row(120)]));
        $this->assertFalse(AbstractLists::sectionsFit([$row(121)]));
        $this->assertTrue(AbstractLists::sectionsFit([$row(5, 6000)]));
        $this->assertFalse(AbstractLists::sectionsFit([$row(5, 6001)]));
    }

    public function test_names_one_per_line_and_their_limits_30_and_120(): void
    {
        $this->assertSame(['A One', 'B Two'], AbstractLists::names("  A One \r\n\r\n B Two\n"));
        $this->assertSame(['A', 'B'], AbstractLists::names([' A ', '', 'B']));

        $this->assertTrue(AbstractLists::namesFit(array_fill(0, 30, 'n')));
        $this->assertFalse(AbstractLists::namesFit(array_fill(0, 31, 'n')));
        $this->assertTrue(AbstractLists::namesFit([str_repeat('n', 120)]));
        $this->assertFalse(AbstractLists::namesFit([str_repeat('n', 121)]));
    }

    public function test_keywords_by_comma_without_doubles_and_their_limits_10_and_60(): void
    {
        $this->assertSame(['Fandom', 'rituals', 'Learning'], AbstractLists::keywords('Fandom, rituals,, fandom , Learning,RITUALS'));
        $this->assertSame(['a', 'B'], AbstractLists::keywords(['a', ' ', 'B', 'b']));

        $this->assertTrue(AbstractLists::keywordsFit(array_fill(0, 10, 'k')));
        $this->assertFalse(AbstractLists::keywordsFit(array_fill(0, 11, 'k')));
        $this->assertTrue(AbstractLists::keywordsFit([str_repeat('k', 60)]));
        $this->assertFalse(AbstractLists::keywordsFit([str_repeat('k', 61)]));
    }

    public function test_references_one_per_line_and_their_limits_80_and_1000(): void
    {
        $this->assertSame(['One', 'Two'], AbstractLists::references("One\n\n  Two  \n"));

        $this->assertTrue(AbstractLists::referencesFit(array_fill(0, 80, 'r')));
        $this->assertFalse(AbstractLists::referencesFit(array_fill(0, 81, 'r')));
        $this->assertTrue(AbstractLists::referencesFit([str_repeat('r', 1000)]));
        $this->assertFalse(AbstractLists::referencesFit([str_repeat('r', 1001)]));
    }

    public function test_lengths_count_characters_not_bytes(): void
    {
        $this->assertTrue(AbstractLists::namesFit([str_repeat("\u{00E9}", 120)]));
        $this->assertFalse(AbstractLists::namesFit([str_repeat("\u{00E9}", 121)]));
        $this->assertTrue(AbstractLists::sectionsFit([['heading' => str_repeat("\u{00FC}", 120), 'text' => str_repeat("\u{00FC}", 6000)]]));
        $this->assertTrue(AbstractLists::referencesFit([str_repeat("\u{4E2D}", 1000)]));
        $this->assertFalse(AbstractLists::keywordsFit([str_repeat("\u{4E2D}", 61)]));
    }

    public function test_a_non_text_item_does_not_fit(): void
    {
        $this->assertFalse(AbstractLists::namesFit(['ok', 5]));
        $this->assertFalse(AbstractLists::keywordsFit([['x']]));
        $this->assertFalse(AbstractLists::referencesFit([null]));
        $this->assertFalse(AbstractLists::sectionsFit(['text']));
        $this->assertFalse(AbstractLists::sectionsFit([['heading' => 'H', 'text' => 7]]));
    }

    public function test_empty_lists_fit(): void
    {
        $this->assertTrue(AbstractLists::sectionsFit([]));
        $this->assertTrue(AbstractLists::namesFit([]));
        $this->assertTrue(AbstractLists::keywordsFit([]));
        $this->assertTrue(AbstractLists::referencesFit([]));
        $this->assertSame([], AbstractLists::sections([]));
        $this->assertSame([], AbstractLists::names(''));
        $this->assertSame([], AbstractLists::keywords(''));
        $this->assertSame([], AbstractLists::references(''));
    }
}
