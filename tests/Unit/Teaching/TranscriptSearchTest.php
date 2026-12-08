<?php

namespace Tests\Unit\Teaching;

use App\Teaching\TranscriptSearch;
use PHPUnit\Framework\TestCase;

/** R3-07: the words of the transcript search. All text is invented. */
class TranscriptSearchTest extends TestCase
{
    public function test_words_are_folded_split_and_short_words_dropped(): void
    {
        $this->assertSame(['cafe', 'naive', 'players'], TranscriptSearch::words('  CAFÉ, naïve  a players! '));
        $this->assertSame([], TranscriptSearch::words(''));
        $this->assertSame([], TranscriptSearch::words('a b ,.'));
    }

    public function test_at_most_ten_words_and_a_hundred_characters_count(): void
    {
        $this->assertCount(10, TranscriptSearch::words(implode(' ', array_fill(0, 20, 'ab'))));
        $this->assertSame([str_repeat('x', 100)], TranscriptSearch::words(str_repeat('x', 300)));
    }

    public function test_a_passage_matches_only_when_it_holds_every_word(): void
    {
        $passages = [[0, 'The café was full'], [30, 'The players left'], [60, 'Café players met']];

        $this->assertSame([true, false, true], TranscriptSearch::filter($passages, ['cafe']));
        $this->assertSame([false, false, true], TranscriptSearch::filter($passages, ['cafe', 'players']));
        $this->assertSame([false, false, false], TranscriptSearch::filter($passages, ['nothing']));
    }

    public function test_an_empty_query_matches_every_passage(): void
    {
        $this->assertSame([true, true], TranscriptSearch::filter([[0, 'One'], [5, 'Two']], []));
        $this->assertSame([], TranscriptSearch::filter([], ['abc']));
    }
}
