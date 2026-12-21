<?php

namespace Tests\Unit\Conference;

use App\Conference\AbstractImportText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R4-08: the byline and section rules of the abstract import, with invented text only. */
class AbstractImportTextTest extends TestCase
{
    public function test_one_semicolon_author_is_kept_as_it_is(): void
    {
        $byline = AbstractImportText::byline('Alex Example, Sample Institute (example), Germany;');

        $this->assertSame('Alex Example, Sample Institute (example), Germany', $byline['byline']);
        $this->assertSame(['Alex Example'], $byline['authors']);
        $this->assertTrue($byline['found']);
        $this->assertNull($byline['problem']);
    }

    public function test_two_and_three_semicolon_authors_are_joined_in_the_book_style(): void
    {
        $two = AbstractImportText::byline('A One, Inst (example), Spain ; B Two, Inst (example), Italy');
        $this->assertSame('A One, Inst (example), Spain and B Two, Inst (example), Italy', $two['byline']);
        $this->assertSame(['A One', 'B Two'], $two['authors']);

        $three = AbstractImportText::byline('A One, Inst, Spain; B Two, Inst and Co, Italy; C Three, Inst, Peru');
        $this->assertSame('A One, Inst, Spain, B Two, Inst and Co, Italy and C Three, Inst, Peru', $three['byline']);
        $this->assertSame(['A One', 'B Two', 'C Three'], $three['authors']);
    }

    public function test_an_author_without_a_name_is_a_problem(): void
    {
        $byline = AbstractImportText::byline('A One, Inst, Spain; , Inst, Italy');

        $this->assertSame('author name missing', $byline['problem']);
        $this->assertFalse($byline['found']);
    }

    public function test_a_piece_without_a_comma_is_a_name(): void
    {
        $this->assertSame(['Solo Author', 'Other'], AbstractImportText::byline('Solo Author; Other')['authors']);
    }

    public function test_a_line_in_threes_gives_every_third_piece(): void
    {
        $line = 'A One, Inst One, Spain, B Two, Inst Two, Italy and C Three, Inst Three, Peru';
        $byline = AbstractImportText::byline($line);

        $this->assertSame($line, $byline['byline']);
        $this->assertSame(['A One', 'B Two', 'C Three'], $byline['authors']);
        $this->assertTrue($byline['found']);
    }

    public function test_a_line_that_does_not_come_in_threes_has_no_names(): void
    {
        $line = 'A One, Institute of Games and Play, Spain';
        $byline = AbstractImportText::byline($line);

        $this->assertSame($line, $byline['byline']);
        $this->assertSame([], $byline['authors']);
        $this->assertFalse($byline['found']);
        $this->assertNull($byline['problem']);
    }

    public function test_a_line_with_names_too_long_has_no_names(): void
    {
        $byline = AbstractImportText::byline(str_repeat('n', 121).', Inst, Spain');

        $this->assertSame([], $byline['authors']);
        $this->assertFalse($byline['found']);
    }

    /** @return array<string, array{string, list<array{heading: string, text: string}>}> */
    public static function abstracts(): array
    {
        return [
            'two headings' => ["Introduction: One.\nMethod: Two.", [['heading' => 'Introduction', 'text' => 'One.'], ['heading' => 'Method', 'text' => 'Two.']]],
            'text before' => ["Words first.\nAims: Then.", [['heading' => '', 'text' => 'Words first.'], ['heading' => 'Aims', 'text' => 'Then.']]],
            'heading alone' => ["Results:\nA line.\n\nAnother line.", [['heading' => 'Results', 'text' => "A line.\n\nAnother line."]]],
            'four words ok' => ['Aims and scope here: yes', [['heading' => 'Aims and scope here', 'text' => 'yes']]],
            'five words not a heading' => ['Aims and scope of the study: yes', [['heading' => '', 'text' => 'Aims and scope of the study: yes']]],
            'lower case start' => ['note: yes', [['heading' => '', 'text' => 'note: yes']]],
            'punctuation not allowed' => ['Why? Because: yes', [['heading' => '', 'text' => 'Why? Because: yes']]],
            'allowed marks' => ["Q&A, part 1/2 It's: ok", [['heading' => "Q&A, part 1/2 It's", 'text' => 'ok']]],
            'too long' => [str_repeat('A', 61).': x', [['heading' => '', 'text' => str_repeat('A', 61).': x']]],
            'line ends' => ["Intro: a\r\nb\rMethod: c", [['heading' => 'Intro', 'text' => "a\n\nb"], ['heading' => 'Method', 'text' => 'c']]],
            'colon later in text' => ['Intro: see Table 1: it helps', [['heading' => 'Intro', 'text' => 'see Table 1: it helps']]],
            'empty' => ["\n\n", []],
        ];
    }

    /** @param  list<array{heading: string, text: string}>  $expected */
    #[DataProvider('abstracts')]
    public function test_sections(string $text, array $expected): void
    {
        $this->assertSame($expected, AbstractImportText::sections($text));
    }

    public function test_bold_marks_are_removed_before_the_headings_are_read(): void
    {
        $this->assertSame([['heading' => 'Intro', 'text' => 'Bold text.']], AbstractImportText::sections('**Intro:** <B>Bold</B> <strong>text</strong>.'));
        $this->assertSame('a b c d', AbstractImportText::unbold('**a** <b>b</b> <STRONG>c</STRONG> <Strong>d'));
        $this->assertSame('<i>kept</i> <bold>', AbstractImportText::unbold('<i>kept</i> <bold>'));
    }
}
