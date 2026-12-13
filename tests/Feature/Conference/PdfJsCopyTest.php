<?php

namespace Tests\Feature\Conference;

use App\Conference\PdfJs;
use Tests\TestCase;

/** R4-32: the platform's own copy of pdf.js stays in step with its README, its folder, the class and the documents. No database. */
class PdfJsCopyTest extends TestCase
{
    private function readme(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/public/vendor/pdfjs/README.md');
    }

    private function root(string $path): string
    {
        return dirname(__DIR__, 3).'/'.$path;
    }

    public function test_readme_version_matches_the_folder_and_the_class(): void
    {
        preg_match('/- Version: \*\*([0-9.]+)\*\*/', $this->readme(), $found);

        $this->assertNotEmpty($found);
        $this->assertSame($found[1], PdfJs::VERSION);
        $this->assertDirectoryExists($this->root('public/vendor/pdfjs/'.$found[1]));
        $this->assertStringContainsString('/vendor/pdfjs/'.$found[1].'/', PdfJs::moduleUrl());
        $this->assertStringContainsString('/vendor/pdfjs/'.$found[1].'/', PdfJs::workerUrl());
        $this->assertStringContainsString('pdfjs-dist-'.$found[1].'.tgz', $this->readme());
    }

    public function test_only_one_version_folder_exists(): void
    {
        $folders = array_filter(glob($this->root('public/vendor/pdfjs/*')) ?: [], 'is_dir');

        $this->assertSame([PdfJs::VERSION], array_map('basename', $folders));
    }

    public function test_the_folder_holds_exactly_the_two_scripts_and_the_license(): void
    {
        $files = array_map('basename', glob($this->root('public/vendor/pdfjs/'.PdfJs::VERSION.'/*')) ?: []);
        sort($files);

        $this->assertSame(['LICENSE', 'pdf.min.mjs', 'pdf.worker.min.mjs'], $files);
        $this->assertStringContainsString('Apache License', (string) file_get_contents(PdfJs::folder().'/LICENSE'));
    }

    public function test_files_match_the_readme_checksums(): void
    {
        preg_match_all('/^\| `([^`]+)` \| `[^`]+` \| `([0-9a-f]{64})` \|$/m', $this->readme(), $rows, PREG_SET_ORDER);

        $this->assertCount(3, $rows);
        foreach ($rows as [, $file, $sum]) {
            $this->assertSame($sum, hash_file('sha256', PdfJs::folder().'/'.$file), $file);
        }
    }

    public function test_readme_names_the_registry_source_and_integrity(): void
    {
        $readme = $this->readme();

        $this->assertStringContainsString('https://registry.npmjs.org/pdfjs-dist/-/pdfjs-dist-'.PdfJs::VERSION.'.tgz', $readme);
        $this->assertMatchesRegularExpression('/`sha512-[A-Za-z0-9+\/]{86}==`/', $readme);
        $this->assertMatchesRegularExpression('/Archive sha256: `[0-9a-f]{64}`/', $readme);
    }

    public function test_mjs_is_served_as_javascript_by_the_htaccess(): void
    {
        $htaccess = (string) file_get_contents($this->root('public/vendor/pdfjs/.htaccess'));

        $this->assertStringContainsString('<IfModule mod_mime.c>', $htaccess);
        $this->assertMatchesRegularExpression('/AddType\s+text\/javascript\s+\.mjs/', $htaccess);
    }

    public function test_decisions_records_the_version(): void
    {
        $this->assertStringContainsString('Version '.PdfJs::VERSION.', legacy build (R4-32)', (string) file_get_contents($this->root('docs/DECISIONS.md')));
    }

    public function test_deploy_lists_pdfjs_in_the_update_dates(): void
    {
        $deploy = (string) file_get_contents($this->root('docs/DEPLOY.md'));

        $this->assertStringContainsString('## Updates on the four fixed dates', $deploy);
        $this->assertStringContainsString('pdf.js', $deploy);
        $this->assertStringContainsString('public/vendor/pdfjs/README.md', $deploy);
    }

    public function test_the_script_passes_is_eval_supported_false(): void
    {
        $script = (string) file_get_contents($this->root('public/js/pdf-viewer.js'));

        $this->assertStringContainsString('isEvalSupported: false', $script);
        $this->assertStringContainsString('enableXfa: false', $script);
        $this->assertStringNotContainsString('innerHTML', $script);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $script);
    }
}
