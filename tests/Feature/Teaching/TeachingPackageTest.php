<?php

namespace Tests\Feature\Teaching;

use App\Console\Commands\DeletePackageTemp;
use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\Package;
use App\Teaching\PackageZip;
use App\Teaching\UnitSlides;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** R3-09: the zip of the package, the temporary files and the limits. All people and texts are invented. */
class TeachingPackageTest extends TestCase
{
    use MakesPackageUnits;
    use MakesSlideFiles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        parent::tearDown();
    }

    private function zipUrl(TeachingUnit $unit): string
    {
        return '/teaching/'.$unit->slug.'/package.zip';
    }

    private function tmpDir(): string
    {
        return Storage::disk('local')->path(PackageZip::TMP_DIR);
    }

    /** @return list<string> */
    private function tmpFiles(): array
    {
        return array_values(array_map('basename', glob($this->tmpDir().'/*') ?: []));
    }

    /** The zip of the answer, opened for reading. */
    private function open(TestResponse $response): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname(), ZipArchive::RDONLY) === true);

        return $zip;
    }

    /** @return list<string> */
    private function names(ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        sort($names);

        return $names;
    }

    public function test_the_zip_opens_and_holds_exactly_the_expected_names_in_its_folder(): void
    {
        $unit = $this->unit();
        $folder = Package::folder($unit->slug);
        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());

        $expected = array_map(fn ($n) => $folder.'/'.$n, ['README.md', 'reading-list.txt', 'slides.md', 'student-handout.md', 'teacher-guide.md', 'transcript.txt', 'worksheet.md']);
        $this->assertSame($expected, $this->names($zip));
        $this->assertSame(Package::files($unit)[1]['text'], $zip->getFromName($folder.'/teacher-guide.md'));
        $this->assertStringContainsString('Version 1.0, last reviewed', (string) $zip->getFromName($folder.'/README.md'));
        $zip->close();
    }

    public function test_the_zip_has_no_transcript_when_there_is_none(): void
    {
        $unit = $this->unit(['transcript' => null]);
        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());

        $this->assertNotContains(Package::folder($unit->slug).'/transcript.txt', $this->names($zip));
        $this->assertCount(6, $this->names($zip));
        $zip->close();
    }

    public function test_the_zip_includes_slides_only_with_the_permission_and_a_file(): void
    {
        $folder = null;

        // Permission and file: real slides, no note.
        $unit = $this->unit();
        $this->withSlides($unit, 'pptx', 'PK-invented-slides');
        $folder = Package::folder($unit->slug);
        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());
        $this->assertContains($folder.'/slides.pptx', $this->names($zip));
        $this->assertNotContains($folder.'/slides.md', $this->names($zip));
        $this->assertSame('PK-invented-slides', $zip->getFromName($folder.'/slides.pptx'));
        $this->assertSame(ZipArchive::CM_STORE, $zip->statName($folder.'/slides.pptx')['comp_method']);
        $this->assertStringContainsString('slides.pptx: the slides of the speaker', (string) $zip->getFromName($folder.'/README.md'));
        $zip->close();

        // A file but no permission: the note.
        $off = $this->unit(['title' => 'Another lecture of invented things']);
        $this->withSlides($off, 'pdf', 'SECRET-SLIDES', share: false);
        $zip = $this->open($this->get($this->zipUrl($off))->assertOk());
        $this->assertContains(Package::folder($off->slug).'/slides.md', $this->names($zip));
        $this->assertNotContains(Package::folder($off->slug).'/slides.pdf', $this->names($zip));
        $this->assertSame(0, count(array_filter($this->names($zip), fn ($n) => str_contains((string) $zip->getFromName($n), 'SECRET-SLIDES'))));
        $zip->close();

        // The permission but no file: the note as well.
        $none = $this->unit(['title' => 'Third lecture of invented things', 'permission_slides_share' => true]);
        $zip = $this->open($this->get($this->zipUrl($none))->assertOk());
        $this->assertContains(Package::folder($none->slug).'/slides.md', $this->names($zip));
        $zip->close();

        // The permission, the type, but the file is gone: the note, no error.
        $gone = $this->unit(['title' => 'Fourth lecture of invented things']);
        $path = $this->withSlides($gone, 'pdf');
        Storage::disk('local')->delete($path);
        $zip = $this->open($this->get($this->zipUrl($gone))->assertOk());
        $this->assertContains(Package::folder($gone->slug).'/slides.md', $this->names($zip));
        $zip->close();
    }

    public function test_an_upload_named_dotdot_x_pdf_is_slides_pdf_inside_the_zip(): void
    {
        $unit = $this->unit();
        $stored = UnitSlides::store($this->pdfFile('../../x.pdf'), $unit->id);
        $this->assertNotNull($stored);
        $unit->forceFill(['slides_path' => $stored, 'slides_ext' => 'pdf', 'permission_slides_share' => true])->save();

        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());
        $folder = Package::folder($unit->slug);

        $this->assertContains($folder.'/slides.pdf', $this->names($zip));
        foreach ($this->names($zip) as $name) {
            $this->assertStringStartsWith($folder.'/', $name);
            $this->assertStringNotContainsString('..', $name);
            $this->assertStringNotContainsString('x.pdf', $name);
        }
        $zip->close();
    }

    public function test_a_slides_file_that_is_a_zip_is_never_opened(): void
    {
        $unit = $this->unit();
        $stored = UnitSlides::store($this->pptxFile('evil.pptx'), $unit->id);
        $unit->forceFill(['slides_path' => $stored, 'slides_ext' => 'pptx', 'permission_slides_share' => true])->save();

        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());

        $this->assertNotContains(Package::folder($unit->slug).'/ppt/presentation.xml', $this->names($zip));
        $this->assertCount(7, $this->names($zip));
        $zip->close();
    }

    public function test_tags_are_removed_from_the_markdown_files_inside_the_zip(): void
    {
        $unit = $this->unit(['title' => 'T <script>alert(1)</script> title', 'activity' => 'Do <img src=x onerror=1> it']);
        $publication = Publication::factory()->create(['title' => 'Study <b>z</b>']);
        $unit->publications()->attach($publication->id, ['position' => 1]);
        $zip = $this->open($this->get($this->zipUrl($unit))->assertOk());

        foreach ($this->names($zip) as $name) {
            $this->assertDoesNotMatchRegularExpression('/<\/?(script|img|b)\b/i', (string) $zip->getFromName($name), $name);
        }
        $this->assertStringContainsString('# T alert(1) title', (string) $zip->getFromName(Package::folder($unit->slug).'/teacher-guide.md'));
        $zip->close();
    }

    public function test_the_zip_answers_404_while_the_unit_is_in_preparation(): void
    {
        $unit = $this->unit([], false);

        $this->get($this->zipUrl($unit))->assertNotFound();
        $this->assertSame([], $this->tmpFiles());
    }

    public function test_the_zip_has_the_download_headers(): void
    {
        $unit = $this->unit();
        $response = $this->get($this->zipUrl($unit))->assertOk();

        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename='.Package::folder($unit->slug).'.zip', str_replace('"', '', (string) $response->headers->get('Content-Disposition')));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(UnitSlides::DOWNLOAD_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertCount(0, $response->headers->getCookies());
    }

    public function test_a_guest_and_a_member_get_the_same_names(): void
    {
        $unit = $this->unit();
        $guest = $this->open($this->get($this->zipUrl($unit))->assertOk());
        $member = $this->open($this->actingAs(User::factory()->create())->get($this->zipUrl($unit))->assertOk());

        $this->assertSame($this->names($guest), $this->names($member));
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_the_temporary_file_has_a_random_name_on_the_private_disk_and_is_gone_after_sending(): void
    {
        $unit = $this->unit();
        $response = $this->get($this->zipUrl($unit))->assertOk();

        $file = $response->baseResponse->getFile()->getPathname();
        $this->assertStringStartsWith(Storage::disk('local')->path('tmp').'/package-', $file);
        $this->assertMatchesRegularExpression('#/package-[A-Za-z0-9]{40}\.zip\z#', $file);
        $this->assertStringNotContainsString(public_path(), $file);
        $this->assertFileExists($file);

        ob_start();
        $response->baseResponse->sendContent();
        $sent = (string) ob_get_clean();

        $this->assertStringStartsWith('PK', $sent);
        $this->assertFileDoesNotExist($file);
        $this->assertSame([], $this->tmpFiles());
    }

    public function test_two_packages_get_two_different_temporary_names(): void
    {
        $unit = $this->unit();
        $one = $this->get($this->zipUrl($unit))->assertOk()->baseResponse->getFile()->getPathname();
        $two = $this->get($this->zipUrl($unit))->assertOk()->baseResponse->getFile()->getPathname();

        $this->assertNotSame($one, $two);
    }

    public function test_a_temporary_file_is_removed_when_building_fails(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pdf');
        $files = Package::files($unit->fresh());

        try {
            (new PackageZip)->build($unit->fresh(), $files, Storage::disk('local')->path('teaching/units/missing.pdf'));
            $this->fail('The build should have failed.');
        } catch (RuntimeException) {
            $this->assertSame([], $this->tmpFiles());
        }
    }

    public function test_a_failed_build_gives_the_503_page_and_a_report(): void
    {
        $this->app->instance(PackageZip::class, new class extends PackageZip
        {
            public function build(TeachingUnit $unit, array $files, ?string $slidesAbsPath): string
            {
                throw new RuntimeException('Could not write.');
            }
        });
        Exceptions::fake();
        $unit = $this->unit();

        $this->get($this->zipUrl($unit))->assertStatus(503)->assertSee('The package cannot be made right now. Please try again later.');
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Could not write.');
    }

    public function test_a_missing_zip_extension_gives_the_503_page_without_the_site_frame_and_without_cookies(): void
    {
        $this->app->instance(PackageZip::class, new class extends PackageZip
        {
            public function available(): bool
            {
                return false;
            }
        });
        $unit = $this->unit();
        $response = $this->get($this->zipUrl($unit))->assertStatus(503);

        $response->assertSee('The package cannot be made right now. Please try again later.');
        $response->assertSee('href="'.url('/teaching/'.$unit->slug).'"', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertStringNotContainsString('<nav', (string) $response->getContent());
        $this->assertSame([], $this->tmpFiles());
    }

    public function test_the_503_page_does_not_answer_for_a_unit_that_does_not_count(): void
    {
        $this->app->instance(PackageZip::class, new class extends PackageZip
        {
            public function available(): bool
            {
                return false;
            }
        });
        $draft = $this->unit(['status' => TeachingUnit::DRAFT]);

        $this->get($this->zipUrl($draft))->assertNotFound();
        $this->get('/teaching/nothing-here/package.zip')->assertNotFound();
    }

    public function test_the_daily_job_removes_old_package_files_only(): void
    {
        $dir = $this->tmpDir();
        @mkdir($dir, 0775, true);
        $old = time() - 2 * 3600;
        $files = [
            'package-old.zip' => $old,
            'package-old2.zip.AbC123' => $old,
            'package-young.zip' => time() - 600,
            'other-old.txt' => $old,
            '.gitignore' => $old,
        ];
        foreach ($files as $name => $time) {
            file_put_contents($dir.'/'.$name, 'x');
            touch($dir.'/'.$name, $time);
        }
        mkdir($dir.'/package-folder', 0775);
        touch($dir.'/package-folder', $old);
        file_put_contents(Storage::disk('local')->path('keep.txt'), 'x');

        $this->artisan('ern:delete-package-temp')->expectsOutput('Deleted 2 leftover package file(s).')->assertSuccessful();

        $left = $this->tmpFiles();
        sort($left);
        $this->assertSame(['other-old.txt', 'package-folder', 'package-young.zip'], $left);
        $this->assertFileExists($dir.'/.gitignore');
        $this->assertFileExists(Storage::disk('local')->path('keep.txt'));
    }

    public function test_the_job_works_when_the_folder_does_not_exist(): void
    {
        $this->artisan('ern:delete-package-temp')->expectsOutput('Deleted 0 leftover package file(s).')->assertSuccessful();
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'ern:delete-package-temp'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
        $this->assertSame(3600, DeletePackageTemp::KEEP_SECONDS);
    }

    public function test_one_network_gets_20_packages_a_minute(): void
    {
        $unit = $this->unit();
        for ($i = 0; $i < 20; $i++) {
            $this->get($this->zipUrl($unit))->assertOk();
        }
        $limited = $this->get($this->zipUrl($unit))->assertStatus(429);
        $this->assertCount(0, $limited->headers->getCookies());

        // Another network still gets its package.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->get($this->zipUrl($unit))->assertOk();
    }

    public function test_the_whole_site_gets_30_packages_a_minute_across_networks(): void
    {
        $unit = $this->unit();
        for ($i = 1; $i <= 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])->get($this->zipUrl($unit))->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])->get($this->zipUrl($unit))->assertStatus(429);
    }

    public function test_the_limit_keys_hold_no_address(): void
    {
        $request = Request::create('/teaching/x/package.zip', 'GET', server: ['REMOTE_ADDR' => '203.0.113.77']);
        $limits = RateLimiter::limiter('teaching-package')($request);

        $this->assertCount(2, $limits);
        $this->assertSame([20, 30], [$limits[0]->maxAttempts, $limits[1]->maxAttempts]);
        foreach ($limits as $limit) {
            $this->assertStringNotContainsString('203.0.113.77', $limit->key);
            $this->assertMatchesRegularExpression('/\Apackage-(net|site)\|[0-9a-f]{64}\z/', $limit->key);
        }
        $this->assertNotSame($limits[0]->key, $limits[1]->key);
    }

    public function test_a_download_stores_and_logs_nothing(): void
    {
        $unit = $this->unit();
        $before = DB::table('teaching_log')->count();

        $this->get($this->zipUrl($unit))->assertOk();

        $this->assertSame($before, DB::table('teaching_log')->count());
        $this->assertSame(0, DB::table('sessions')->count());
    }
}
