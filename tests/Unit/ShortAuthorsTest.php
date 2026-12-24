<?php

namespace Tests\Unit;

use App\Atlas\ShortAuthors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShortAuthorsTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function lines(): array
    {
        return [
            'one' => ['Example, A.', 'Example'],
            'two' => ['Example, A., & Sample, B. C.', 'Example and Sample'],
            'three' => ['Example, A., Sample, B., & Test, C.', 'Example et al.'],
            'junior' => ['Example, A., Jr., & van der Sample, B.', 'Example and van der Sample'],
            'et al.' => ['Example, A., et al.', 'Example et al.'],
            'ellipsis' => ['Example, A., . . . Sample, B.', 'Example et al.'],
            'organization' => ['Sport and Health Council (example)', 'Sport and Health Council (example)'],
            'older form, one' => ['Example, Alex', 'Example'],
            'older form, more' => ['Example, Alex; Sample, Bo', 'Example et al.'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('lines')]
    public function test_the_line_of_an_entry(string $line, string $short): void
    {
        $this->assertSame($short, ShortAuthors::ofLine($line));
    }

    public function test_the_names_of_an_abstract(): void
    {
        $this->assertSame('van der Example', ShortAuthors::ofNames(['Alex van der Example']));
        $this->assertSame('Example and Sample', ShortAuthors::ofNames(['Alex Example', '', 'Bo Sample']));
        $this->assertSame('Example et al.', ShortAuthors::ofNames(['Alex Example', 'Bo Sample', 'Cy Test']));
        $this->assertSame('', ShortAuthors::ofNames([]));
    }
}
