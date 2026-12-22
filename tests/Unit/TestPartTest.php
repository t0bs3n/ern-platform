<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/** R1-61: the MySQL run on GitHub is split into parts. No test may fall out of all of them. */
class TestPartTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function setUp(): void
    {
        parent::setUp();
        require_once $this->root().'/scripts/test-part.php';
    }

    public function test_every_test_file_is_in_exactly_one_part(): void
    {
        $all = [];
        foreach (Finder::create()->files()->in([$this->root().'/tests/Unit', $this->root().'/tests/Feature'])->name('*Test.php') as $file) {
            $all[] = substr($file->getPathname(), strlen($this->root()) + 1);
        }
        $this->assertContains('tests/Unit/TestPartTest.php', $all);

        foreach ([1, 3, 4] as $parts) {
            $dealt = test_parts($this->root(), $parts);
            $this->assertSame(range(1, $parts), array_keys($dealt));
            $this->assertNotContains([], $dealt);
            // As lists, so that a file in two parts would show.
            $this->assertEqualsCanonicalizing($all, array_merge(...array_values($dealt)));
        }
    }

    public function test_the_suites_have_no_other_kind_of_entry(): void
    {
        // The script reads only <directory> entries. A <file>, an <exclude> or an own suffix would be lost in the parts.
        $xml = simplexml_load_file($this->root().'/phpunit.xml');
        $this->assertSame(['tests/Unit', 'tests/Feature'], array_map('strval', $xml->xpath('//testsuite/*')));
        $this->assertSame([], $xml->xpath('//testsuite/*/@*'));
        $this->assertSame([], $xml->xpath('//testsuite/*[not(self::directory)]'));
    }

    public function test_the_settings_of_a_part_differ_from_the_whole_only_in_the_files(): void
    {
        $whole = (string) file_get_contents($this->root().'/phpunit.xml');
        $files = test_parts($this->root(), 4)[2];
        $part = (string) test_part_xml($whole, $files);

        $this->assertSame($files, array_map('strval', simplexml_load_string($part)->xpath('//testsuite/*')));
        $without = fn (string $xml) => preg_replace('#<testsuites>.*</testsuites>#s', '', $xml);
        $this->assertSame($without($whole), $without($part));
        $this->assertNull(test_part_xml('<phpunit></phpunit>', $files));
    }

    public function test_wrong_numbers_are_refused(): void
    {
        foreach (['', '0 4', '5 4', '1 0', 'x y'] as $arguments) {
            exec(PHP_BINARY.' '.escapeshellarg($this->root().'/scripts/test-part.php').' '.$arguments.' 2>&1', $out, $code);
            $this->assertSame(1, $code, $arguments);
        }
    }
}
