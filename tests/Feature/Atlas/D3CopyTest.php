<?php

namespace Tests\Feature\Atlas;

use App\Atlas\D3;
use Tests\TestCase;

/** R9-17: the platform's own copy of d3 stays in step with its README, its folder, the class and the documents. No database. */
class D3CopyTest extends TestCase
{
    private function read(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }

    public function test_the_version_is_the_same_everywhere(): void
    {
        preg_match('/- Version: \*\*([0-9.]+)\*\*/', $this->read('public/vendor/d3/README.md'), $found);
        $this->assertSame(D3::VERSION, $found[1] ?? null);
        $this->assertSame([D3::VERSION], array_map('basename', array_filter(glob(base_path('public/vendor/d3/*')) ?: [], 'is_dir')));
        $this->assertStringContainsString('https://registry.npmjs.org/d3/-/d3-'.D3::VERSION.'.tgz', $this->read('public/vendor/d3/README.md'));
        $this->assertStringStartsWith('// https://d3js.org v'.D3::VERSION.' ', (string) file_get_contents(D3::folder().'/d3.min.js'));
        $this->assertStringContainsString('Version '.D3::VERSION.' (R9-17)', $this->read('docs/DECISIONS.md'));
        $this->assertStringContainsString('public/vendor/d3/README.md', $this->read('docs/DEPLOY.md'));
    }

    public function test_the_folder_holds_the_script_and_the_license_as_released(): void
    {
        preg_match_all('/^\| `([^`]+)` \| `[^`]+` \| `([0-9a-f]{64})` \|$/m', $this->read('public/vendor/d3/README.md'), $rows, PREG_SET_ORDER);
        $files = array_values(array_diff(scandir(D3::folder()) ?: [], ['.', '..']));
        sort($files);
        $this->assertSame(['LICENSE', 'd3.min.js'], $files);
        $this->assertSame($files, collect($rows)->pluck(1)->sort()->values()->all());
        foreach ($rows as [, $file, $sum]) {
            $this->assertSame($sum, hash_file('sha256', D3::folder().'/'.$file), $file);
        }
        $this->assertStringContainsString('Permission to use, copy, modify, and/or distribute this software', (string) file_get_contents(D3::folder().'/LICENSE'));
    }

    public function test_the_script_comes_from_this_site_and_loads_nothing(): void
    {
        $this->assertSame('/vendor/d3/'.D3::VERSION.'/d3.min.js', D3::scriptUrl());
        $this->assertFileExists(public_path(D3::scriptUrl()));
        // Names of formats (www.w3.org) and the notice of the author, no other address.
        preg_match_all('#https?://[a-z0-9.\-]+#', (string) file_get_contents(D3::folder().'/d3.min.js'), $found);
        $this->assertSame([], array_values(array_diff(array_unique($found[0]), ['https://d3js.org', 'http://www.w3.org'])));
    }
}
