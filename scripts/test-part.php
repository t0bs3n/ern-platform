<?php

/*
 * Splits the tests into parts that run at the same time (R1-61): php scripts/test-part.php <part> <parts>
 * writes phpunit.part.xml, a copy of phpunit.xml that holds only the test files of that part. Every test file is in
 * exactly one part (tests/Unit/TestPartTest.php). Used only by the MySQL run on GitHub.
 */

/** @return list<string> every test file of the suites in phpunit.xml, relative to the project */
function test_files(string $root): array
{
    $files = [];
    foreach (simplexml_load_file($root.'/phpunit.xml')->xpath('//testsuite/directory') as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    $files = array_values(array_unique($files));
    sort($files);

    return $files;
}

/**
 * Deals the files out: the slowest first, each to the part with the least work so far.
 *
 * @return array<int, list<string>> part number (from 1) to its files
 */
function test_parts(string $root, int $parts): array
{
    $work = [];
    foreach (test_files($root) as $file) {
        $code = (string) file_get_contents($root.'/'.$file);
        // Tests that build all tables anew each time are by far the slowest.
        $work[$file] = max(1, substr_count($code, 'function test_')) * (str_contains($code, 'use DatabaseMigrations;') ? 20 : 1);
    }
    uksort($work, fn (string $a, string $b) => [$work[$b], $a] <=> [$work[$a], $b]);

    $dealt = array_fill(1, $parts, []);
    $sums = array_fill(1, $parts, 0);
    foreach ($work as $file => $amount) {
        $part = array_search(min($sums), $sums, true);
        $dealt[$part][] = $file;
        $sums[$part] += $amount;
    }

    return $dealt;
}

/**
 * The settings of phpunit.xml with only the given files as tests, or null when it has no <testsuites>.
 *
 * @param  list<string>  $files
 */
function test_part_xml(string $xml, array $files): ?string
{
    $suite = "<testsuites>\n        <testsuite name=\"Part\">\n".implode('', array_map(fn (string $f) => "            <file>$f</file>\n", $files))."        </testsuite>\n    </testsuites>";
    $part = preg_replace('#<testsuites>.*</testsuites>#s', $suite, $xml, 1, $count);

    return $count === 1 ? $part : null;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $part = (int) ($argv[1] ?? 0);
    $parts = (int) ($argv[2] ?? 0);
    if ($parts < 1 || $parts > 20 || $part < 1 || $part > $parts) {
        fwrite(STDERR, "Use: php scripts/test-part.php <part> <parts>\n");
        exit(1);
    }
    $root = dirname(__DIR__);
    $files = test_parts($root, $parts)[$part];
    if ($files === []) {
        fwrite(STDERR, "This part has no test files.\n");
        exit(1);
    }
    $xml = test_part_xml((string) file_get_contents($root.'/phpunit.xml'), $files);
    if ($xml === null || file_put_contents($root.'/phpunit.part.xml', $xml) === false) {
        fwrite(STDERR, "phpunit.part.xml could not be written.\n");
        exit(1);
    }
    echo 'Part '.$part.' of '.$parts.': '.count($files).' of '.count(test_files($root))." test files.\n";
}
