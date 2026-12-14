<?php

namespace Tests\Unit\Conference;

use App\Conference\WordCount;
use PHPUnit\Framework\TestCase;

/** R5-02: the word count of the mockup's `subWords()`: trim, then split on runs of white space. */
class WordCountTest extends TestCase
{
    public function test_it_counts_like_the_mockup_with_line_breaks_tabs_and_double_spaces(): void
    {
        $this->assertSame(8, WordCount::text("  One two\tthree  four\nfive\r\n\r\nsix seven   eight \n"));
        $this->assertSame(1, WordCount::text('word'));
        $this->assertSame(3, WordCount::text("a\u{0B}b\u{0C}c"));
    }

    public function test_empty_and_blank_sections_count_zero(): void
    {
        $this->assertSame(0, WordCount::text(null));
        $this->assertSame(0, WordCount::text(''));
        $this->assertSame(0, WordCount::text(" \n\t \r\n"));
        $this->assertSame(0, WordCount::text("\u{A0}\u{3000}\u{FEFF}"));
    }

    public function test_unicode_spaces_split_words(): void
    {
        // What JavaScript's \s splits on: no-break space, ideographic space, U+2003 and U+FEFF. U+0085 is not one of them.
        $this->assertSame(5, WordCount::text("a\u{A0}b\u{3000}c\u{2003}d\u{FEFF}e"));
        $this->assertSame(2, WordCount::text("\u{FEFF} a \u{A0} b \u{3000}"));
        $this->assertSame(1, WordCount::text("a\u{85}b"));
        $this->assertSame(2, WordCount::text('Café über'));
    }

    public function test_the_references_count(): void
    {
        $this->assertSame(7, WordCount::of(['one two', null, 'three', '', '  ', 'four'], "five six\nseven"));
        $this->assertSame(0, WordCount::of([], null));
        $this->assertSame(2, WordCount::of([], ' a b '));
    }
}
