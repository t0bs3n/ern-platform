<?php

namespace Tests\Unit;

use App\Database\ApaAuthors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R2-06: the author cell of the database import. Invented names only. */
class ApaAuthorsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function accepted(): array
    {
        return [
            'one author' => ['Example, A.'],
            'three authors' => ['Example, A., Sample, S. B., & Test, C.'],
            'two authors' => ['Example, A., & Sample, S. B.'],
            'prefix' => ['van der Example, J.'],
            'double name' => ['Example-Sample, A.-M.'],
            'accents' => ['Ñúñez, Á., & Øster, B.'],
            'apostrophe' => ["O'Example, D."],
            'typographic apostrophe' => ['O’Example, D.'],
            'et al' => ['Example, A., et al.'],
            'et al with more names' => ['Example, A., Sample, B., et al.'],
            'junior' => ['Sample, J., Jr., & Test, C.'],
            'organization' => ['Example Esports Federation'],
            'organization with a note' => ['Example Esports Federation (example)'],
            'organization with and' => ['Sport and Health Council (example)'],
            'ellipsis' => ['Example, A., Sample, B., . . . Test, C.'],
            'dots ellipsis' => ['Example, A., Sample, B., ... Test, C.'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_cell_in_apa_form_is_accepted(string $cell): void
    {
        $this->assertNull(ApaAuthors::problem($cell), $cell);
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'and between names' => ['Example, A. and Sample, B.'],
            'and between names without commas' => ['Example A. and Sample B.'],
            'und between names' => ['Example, A. und Sample, B.'],
            'semicolon' => ['Example, A.; Sample, B.'],
            'no ampersand' => ['Example, A., Sample, B.'],
            'ampersand without comma' => ['Example, A. & Sample, B.'],
            'two ampersands' => ['Example, A., & Sample, B., & Test, C.'],
            'no comma after the surname' => ['Example A., Sample, B., & Test, C.'],
            'first name' => ['Example, Alex'],
            'trailing comma' => ['Example, A.,'],
            'digit' => ['Example, A., & Sample, 2B.'],
            'empty' => [''],
            'only a comma' => [','],
            'initials missing' => ['Example, , & Sample, B.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_cell_outside_the_form_is_refused(string $cell): void
    {
        $this->assertNotNull(ApaAuthors::problem($cell), $cell);
    }

    public function test_more_than_two_hundred_authors_are_refused(): void
    {
        $many = implode(', ', array_fill(0, 200, 'Example, A.')).', & Test, C.';

        $this->assertNotNull(ApaAuthors::problem($many));
        $this->assertNull(ApaAuthors::problem(implode(', ', array_fill(0, 199, 'Example, A.')).', & Test, C.'));
    }

    public function test_a_long_name_without_a_comma_is_not_an_organization(): void
    {
        $this->assertNotNull(ApaAuthors::problem(str_repeat('a', 201)));
        $this->assertNull(ApaAuthors::problem(str_repeat('a', 200)));
    }

    public function test_the_reason_never_holds_the_cell(): void
    {
        $this->assertSame('not in APA form', ApaAuthors::problem('Secret, Alex'));
    }
}
