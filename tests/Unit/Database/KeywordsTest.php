<?php

namespace Tests\Unit\Database;

use App\Database\Keywords;
use PHPUnit\Framework\TestCase;

/** R2-27: the form in which keywords are stored. */
class KeywordsTest extends TestCase
{
    public function test_splits_trims_and_joins_with_semicolons(): void
    {
        $this->assertSame(['esports; team play; Motivation', null], Keywords::parse("esports;  team \t  play ;Motivation"));
    }

    public function test_drops_empty_parts_and_repeats_ignoring_capitals(): void
    {
        [$value, $problem] = Keywords::parse(';; Esports; ; esports ;ESPORTS; Motivation;');

        $this->assertNull($problem);
        $this->assertSame('Esports; Motivation', $value);
    }

    public function test_empty_input_is_null(): void
    {
        $this->assertSame([null, null], Keywords::parse(null));
        $this->assertSame([null, null], Keywords::parse(''));
        $this->assertSame([null, null], Keywords::parse(' ; ;  '));
    }

    public function test_refuses_a_comma(): void
    {
        $this->assertSame([null, 'comma'], Keywords::parse('esports, motivation'));
    }

    public function test_refuses_more_than_twelve(): void
    {
        $this->assertNull(Keywords::parse(implode(';', range(1, 12)))[1]);
        $this->assertSame([null, 'too_many'], Keywords::parse(implode(';', range(1, 13))));
    }

    public function test_refuses_a_keyword_over_sixty_characters(): void
    {
        $this->assertNull(Keywords::parse(str_repeat('a', 60))[1]);
        $this->assertSame([null, 'too_long'], Keywords::parse(str_repeat('a', 61)));
    }

    public function test_refuses_a_keyword_without_letters_or_digits(): void
    {
        $this->assertSame([null, 'no_letters'], Keywords::parse('esports; --- ; games'));
        $this->assertSame(['2026', null], Keywords::parse('2026'));
    }
}
