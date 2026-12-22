<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use App\Teaching\UnitSlides;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-05: the speaker's slides in the draft, the download to check, and publishing them. */
class TeachingSlidesTest extends TestCase
{
    use MakesSlideFiles;
    use RefreshDatabase;

    private User $team;

    private TeachingUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->unit = TeachingUnit::factory()->recordingOnly()->create(['permission_slides_share' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        parent::tearDown();
    }

    private function url(string $tail = '/slides'): string
    {
        return '/admin/teaching/units/'.$this->unit->id.$tail;
    }

    private function stamp(): string
    {
        return (string) UnitDraft::stamp($this->unit->fresh());
    }

    private function add(?UploadedFile $file, ?string $stamp = null): TestResponse
    {
        return $this->actingAs($this->team)->from('/admin/teaching/units/'.$this->unit->id)
            ->post($this->url(), ['slides' => $file, 'draft_saved_at' => $stamp ?? $this->stamp()]);
    }

    private function remove(?string $stamp = null): TestResponse
    {
        return $this->actingAs($this->team)->from('/admin/teaching/units/'.$this->unit->id)
            ->delete($this->url(), ['draft_saved_at' => $stamp ?? $this->stamp()]);
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk('local')->allFiles();
    }

    /** A file that is already published, as a unit would hold it. */
    private function publishedFile(string $letter = 'p', string $ext = 'pdf'): string
    {
        $path = 'teaching/units/'.$this->unit->id.'/slides-'.str_repeat($letter, 40).'.'.$ext;
        Storage::disk('local')->put($path, 'published '.$letter);
        $this->unit->forceFill(['slides_path' => $path, 'slides_ext' => $ext])->save();

        return $path;
    }

    public function test_pdf_pptx_and_odp_are_accepted(): void
    {
        foreach ([[fn () => $this->pdfFile(), 'pdf', 'PDF'], [fn () => $this->pptxFile(), 'pptx', 'PowerPoint'], [fn () => $this->odpFile(), 'odp', 'OpenDocument']] as [$make, $ext, $label]) {
            $this->add($make())->assertSessionHasNoErrors()->assertSessionHas('status', 'The slides are in the draft. They go public only when you publish.');

            $draft = $this->unit->fresh()->draft;
            $this->assertSame($ext, $draft['slides_ext']);
            $this->assertStringEndsWith('.'.$ext, $draft['slides_path']);
            // The new file is shown by its type, never by a name.
            $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id)->assertSee($label)->assertSee('New file in the draft');
            $this->travel(2)->seconds();
        }
        // Only the last file is left: each one replaced the one before.
        $this->assertCount(1, $this->files());
    }

    /** @return array<string, array{string, string}> */
    public static function refusedFiles(): array
    {
        return [
            'svg' => ['svg', 'picture.svg'],
            'svg named pdf' => ['svg', 'picture.pdf'],
            'html' => ['html', 'page.html'],
            'html named pdf' => ['html', 'page.pdf'],
            'exe' => ['exe', 'program.exe'],
            'exe renamed to pdf' => ['exe', 'program.pdf'],
            'exe renamed to pptx' => ['exe', 'program.pptx'],
            'plain zip named pptx' => ['zip', 'archive.pptx'],
            'no extension' => ['pdf', 'slides'],
        ];
    }

    #[DataProvider('refusedFiles')]
    public function test_other_types_are_refused(string $kind, string $name): void
    {
        $file = match ($kind) {
            'svg' => $this->fileWith('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', $name),
            'html' => $this->fileWith('<html><body><script>alert(1)</script></body></html>', $name),
            'exe' => $this->exeFile($name),
            'zip' => $this->fileWith("PK\x03\x04\x14\x00\x00\x00\x00\x00".str_repeat("\0", 40), $name),
            default => $this->pdfFile($name),
        };

        // A real PDF without an extension in its name is refused by the extension rule, the others by the content.
        $this->add($file)->assertSessionHasErrors(['slides' => 'Choose a PDF, PowerPoint (.pptx) or OpenDocument (.odp) file.']);
        $this->assertSame([], $this->files());
        $this->assertNull($this->unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_type_comes_from_the_content_not_from_the_name(): void
    {
        $this->add($this->pptxFile('really-a-presentation.pdf'))->assertSessionHasNoErrors();

        $draft = $this->unit->fresh()->draft;
        $this->assertSame('pptx', $draft['slides_ext']);
        $this->assertStringEndsWith('.pptx', $draft['slides_path']);
    }

    public function test_no_file_is_a_plain_error(): void
    {
        $this->add(null)->assertSessionHasErrors(['slides' => 'Choose a file.']);
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_a_file_over_25_mb_is_refused(): void
    {
        $this->add($this->pdfFile('big.pdf', 26 * 1024 * 1024))->assertSessionHasErrors(['slides' => 'The file is too large. At most 25 MB.']);
        $this->assertSame([], $this->files());

        // Just under the limit is fine.
        $this->add($this->pdfFile('large.pdf', 24 * 1024 * 1024))->assertSessionHasNoErrors();
        $this->assertCount(1, $this->files());
    }

    public function test_a_failed_upload_says_the_file_is_too_large(): void
    {
        // PHP reports a file over upload_max_filesize as a failed upload.
        $path = $this->pdfFile()->getPathname();
        $failed = new UploadedFile($path, 'slides.pdf', null, UPLOAD_ERR_INI_SIZE, true);

        $this->add($failed)->assertSessionHasErrors(['slides' => 'The file is too large. At most 25 MB.']);
        $this->assertSame([], $this->files());
    }

    public function test_the_413_page_says_the_file_is_too_large(): void
    {
        // The framework answers before the session starts when the whole request is over post_max_size.
        $raw = trim((string) ini_get('post_max_size'));
        $bytes = (int) $raw * match (strtoupper(substr($raw, -1))) {
            'G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024, default => 1
        };
        if ($bytes <= 0) {
            $this->markTestSkipped('post_max_size has no limit on this machine.');
        }

        $this->actingAs($this->team)->call('POST', $this->url(), [], [], [], ['CONTENT_LENGTH' => $bytes + 1])
            ->assertStatus(413)
            ->assertSee('The file is too large. At most 25 MB.')
            ->assertSee('Back to the teaching library');
    }

    public function test_upload_is_refused_without_the_share_permission(): void
    {
        $this->unit->forceFill(['permission_slides_share' => false])->save();

        $this->add($this->pdfFile())->assertSessionHasErrors(['slides' => 'The speaker has not allowed the slides to be shared. Record the permission first.']);

        $this->assertSame([], $this->files());
        $this->assertNull($this->unit->fresh()->draft);
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id)
            ->assertSee('The speaker has not allowed the slides to be shared. Record the permission first.')
            ->assertDontSee('Add the slides');
    }

    public function test_the_share_permission_is_checked_again_on_the_locked_row(): void
    {
        // The permission is taken away after the first check, as by a second person at the same moment.
        $loads = 0;
        TeachingUnit::retrieved(function (TeachingUnit $unit) use (&$loads): void {
            if (++$loads > 1) {
                DB::table('teaching_units')->where('id', $unit->id)->update(['permission_slides_share' => false]);
                $unit->setRawAttributes(array_merge($unit->getAttributes(), ['permission_slides_share' => false]), true);
            }
        });

        $this->add($this->pdfFile())->assertSessionHasErrors(['slides' => 'The speaker has not allowed the slides to be shared. Record the permission first.']);

        $this->assertGreaterThan(1, $loads);
        $this->assertSame([], $this->files());
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_the_413_page_elsewhere_is_general(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $this->actingAs($editor)->call('POST', '/admin/news', [], [], [], ['CONTENT_LENGTH' => 4 * 1024 ** 3])
            ->assertStatus(413)
            ->assertSee('The file is too large. Go back and choose a smaller file.')
            ->assertDontSee('25 MB')
            ->assertDontSee('teaching library');
    }

    public function test_the_file_is_in_private_storage_with_the_detected_extension_and_a_random_name(): void
    {
        $this->add($this->pdfFile('My Talk Final.pdf'))->assertSessionHasNoErrors();

        $path = $this->unit->fresh()->draft['slides_path'];
        $this->assertMatchesRegularExpression('#\Ateaching/units/'.$this->unit->id.'/slides-[A-Za-z0-9]{40}\.pdf\z#', $path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
        $this->assertFileDoesNotExist(public_path($path));

        $this->add($this->pdfFile('My Talk Final.pdf'))->assertSessionHasNoErrors();
        $this->assertNotSame($path, $this->unit->fresh()->draft['slides_path']);
    }

    public function test_the_original_name_appears_nowhere(): void
    {
        $name = 'Zebra-Secret-Speaker-Slides.pdf';
        $this->add($this->pdfFile($name))->assertSessionHasNoErrors();

        $everything = json_encode(DB::table('teaching_units')->get()).json_encode(DB::table('teaching_log')->get()).implode(' ', $this->files());
        $this->assertStringNotContainsString('Zebra', $everything);
        $page = $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id);
        $this->assertStringNotContainsString('Zebra', $page->getContent());
        $download = $this->actingAs($this->team)->get($this->url());
        $this->assertStringNotContainsString('Zebra', (string) $download->headers);
    }

    public function test_replacing_in_the_draft_deletes_the_previous_draft_file_but_not_the_published_one(): void
    {
        $published = $this->publishedFile();

        $this->add($this->pdfFile())->assertSessionHasNoErrors();
        $first = $this->unit->fresh()->draft['slides_path'];
        $this->travel(2)->seconds();
        $this->add($this->pptxFile())->assertSessionHasNoErrors();
        $second = $this->unit->fresh()->draft['slides_path'];

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
        Storage::disk('local')->assertExists($published);
        $this->assertSame($published, $this->unit->fresh()->slides_path);
        $this->assertSame(2, TeachingLog::where('action', TeachingLog::DRAFT_SAVED)->count());
    }

    public function test_adding_slides_keeps_the_rest_of_the_draft(): void
    {
        $this->unit->forceFill(['draft' => array_replace(UnitDraft::merge($this->unit, []), ['title' => 'A draft title']), 'draft_saved_at' => now()->subMinute()])->save();

        $this->add($this->pdfFile())->assertSessionHasNoErrors();

        $draft = $this->unit->fresh()->draft;
        $this->assertSame('A draft title', $draft['title']);
        $this->assertArrayHasKey('slides_path', $draft);
    }

    public function test_remove_the_slides(): void
    {
        // A file only in the draft: it goes, and the key goes with it.
        $this->add($this->pdfFile())->assertSessionHasNoErrors();
        $draftFile = $this->unit->fresh()->draft['slides_path'];
        $this->travel(2)->seconds();

        $this->remove()->assertSessionHasNoErrors()->assertSessionHas('status');

        Storage::disk('local')->assertMissing($draftFile);
        $this->assertArrayNotHasKey('slides_path', $this->unit->fresh()->draft);
        $this->remove($this->stamp())->assertSessionHasErrors(['slides' => 'Nothing changed: there are no slides.']);
    }

    public function test_removing_published_slides_takes_effect_on_publishing(): void
    {
        $published = $this->publishedFile();

        $this->remove($this->stamp())->assertSessionHasNoErrors();

        // The draft says: remove. The published file stays until the next publishing.
        Storage::disk('local')->assertExists($published);
        $this->assertNull($this->unit->fresh()->draft['slides_path']);
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id)->assertSee('No slides yet.');

        $this->actingAs($this->team)->post($this->url('/publish'), ['status' => 'draft', 'draft_saved_at' => $this->stamp()])->assertSessionHasNoErrors();

        $this->assertNull($this->unit->fresh()->slides_path);
        $this->assertNull($this->unit->fresh()->slides_ext);
        Storage::disk('local')->assertMissing($published);
    }

    public function test_a_stale_upload_is_refused_and_the_new_file_deleted(): void
    {
        $this->add($this->pdfFile())->assertSessionHasNoErrors();
        $before = $this->files();
        $draft = $this->unit->fresh()->draft;

        $this->add($this->pptxFile(), '12345')->assertSessionHasErrors(['slides' => 'Someone else saved this draft in the meantime. Reload the page.']);
        // A form that never saw a draft is stale too.
        $this->add($this->pptxFile(), '')->assertSessionHasErrors(['slides' => 'Someone else saved this draft in the meantime. Reload the page.']);
        $this->add($this->pptxFile(), 'abc')->assertSessionHasErrors('slides');

        $this->assertSame($before, $this->files());
        $this->assertSame($draft, $this->unit->fresh()->draft);
        $this->remove('12345')->assertSessionHasErrors(['slides' => 'Someone else saved this draft in the meantime. Reload the page.']);
        $this->assertSame($before, $this->files());
    }

    public function test_the_download_is_an_attachment_with_nosniff_no_store_and_sandbox(): void
    {
        $this->add($this->pdfFile('Zebra.pdf'))->assertSessionHasNoErrors();

        $response = $this->actingAs($this->team)->get($this->url())->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('slides-'.$this->unit->slug.'-draft.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        // The site's own policy does not replace the sandbox policy of the download.
        $this->assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('%PDF-1.4', $response->streamedContent());
    }

    public function test_the_download_of_a_published_file_and_the_fixed_type_of_each_extension(): void
    {
        foreach (['pdf' => 'application/pdf', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'odp' => 'application/vnd.oasis.opendocument.presentation'] as $ext => $type) {
            $this->publishedFile($ext === 'pdf' ? 'p' : ($ext === 'pptx' ? 'q' : 'r'), $ext);

            $response = $this->actingAs($this->team)->get($this->url())->assertOk();

            $this->assertSame($type, $response->headers->get('Content-Type'));
            $this->assertStringContainsString('slides-'.$this->unit->slug.'.'.$ext, (string) $response->headers->get('Content-Disposition'));
            $this->assertStringNotContainsString('-draft', (string) $response->headers->get('Content-Disposition'));
        }
    }

    public function test_download_without_slides_is_404(): void
    {
        $this->actingAs($this->team)->get($this->url())->assertNotFound();

        // A row that points to a file that is gone, or to a path this code never made.
        $this->unit->forceFill(['slides_path' => 'teaching/units/'.$this->unit->id.'/slides-'.str_repeat('z', 40).'.pdf', 'slides_ext' => 'pdf'])->save();
        $this->actingAs($this->team)->get($this->url())->assertNotFound();
        Storage::disk('local')->put('secret.txt', 'private');
        $this->unit->forceFill(['slides_path' => 'secret.txt', 'slides_ext' => 'pdf'])->save();
        $this->actingAs($this->team)->get($this->url())->assertNotFound();
    }

    public function test_publishing_swaps_the_file_and_deletes_the_old_one(): void
    {
        $old = $this->publishedFile();
        $this->add($this->pptxFile())->assertSessionHasNoErrors();
        $new = $this->unit->fresh()->draft['slides_path'];

        $this->actingAs($this->team)->post($this->url('/publish'), ['status' => 'draft', 'draft_saved_at' => $this->stamp()])
            ->assertSessionHasNoErrors();

        $unit = $this->unit->fresh();
        $this->assertSame($new, $unit->slides_path);
        $this->assertSame('pptx', $unit->slides_ext);
        $this->assertNull($unit->draft);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($new);
        $this->assertSame([$new], $this->files());
    }

    public function test_publishing_without_a_slides_key_leaves_the_slides(): void
    {
        $old = $this->publishedFile();
        $this->actingAs($this->team)->put('/admin/teaching/units/'.$this->unit->id, ['title' => 'A kept title', 'draft_saved_at' => $this->stamp()])->assertSessionHasNoErrors();

        $this->actingAs($this->team)->post($this->url('/publish'), ['status' => 'draft', 'draft_saved_at' => $this->stamp()])->assertSessionHasNoErrors();

        $this->assertSame($old, $this->unit->fresh()->slides_path);
        Storage::disk('local')->assertExists($old);
    }

    public function test_publishing_draft_slides_without_share_is_refused(): void
    {
        $this->add($this->pdfFile())->assertSessionHasNoErrors();
        $path = $this->unit->fresh()->draft['slides_path'];
        // The permission goes away by a path that does not clean the draft (a hand edit of the row).
        DB::table('teaching_units')->where('id', $this->unit->id)->update(['permission_slides_share' => false]);

        $this->actingAs($this->team)->post($this->url('/publish'), ['status' => 'draft', 'draft_saved_at' => $this->stamp()])
            ->assertSessionHasErrors(['slides' => 'The speaker has not allowed the slides to be shared.']);

        $unit = $this->unit->fresh();
        $this->assertSame(0, $unit->version_minor);
        $this->assertNull($unit->slides_path);
        $this->assertNotNull($unit->draft);
        Storage::disk('local')->assertExists($path);
    }

    public function test_publishing_a_draft_whose_file_is_missing_is_refused(): void
    {
        $this->add($this->pdfFile())->assertSessionHasNoErrors();
        Storage::disk('local')->delete($this->unit->fresh()->draft['slides_path']);

        $this->actingAs($this->team)->post($this->url('/publish'), ['status' => 'draft', 'draft_saved_at' => $this->stamp()])
            ->assertSessionHasErrors(['slides' => 'The slides file of the draft is missing. Add the slides again.']);
        $this->assertNotNull($this->unit->fresh()->draft);
        $this->assertNull($this->unit->fresh()->slides_path);
    }

    public function test_the_stored_path_check_and_the_content_types(): void
    {
        $this->assertTrue(UnitSlides::isStoredPath('teaching/units/12/slides-'.str_repeat('a', 40).'.pptx'));
        foreach (['', null, 5, '../secret.txt', 'teaching/units/12/slides-short.pdf', 'teaching/units/12/../../.env', 'teaching/units/x/slides-'.str_repeat('a', 40).'.pdf', 'teaching/units/12/slides-'.str_repeat('a', 40).'.exe'] as $bad) {
            $this->assertFalse(UnitSlides::isStoredPath($bad), var_export($bad, true));
        }
        $this->assertSame('application/pdf', UnitSlides::contentType('pdf'));
        $this->assertSame('application/octet-stream', UnitSlides::contentType('exe'));
    }

    public function test_the_help_lines_are_on_the_page(): void
    {
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id)
            ->assertSee('Slides of the speaker')
            ->assertSee('No slides yet.')
            ->assertSee('PDF, PowerPoint (.pptx) or OpenDocument (.odp), at most 25 MB.')
            ->assertSee('Files are not checked for viruses. Open them only with up-to-date software.')
            ->assertSee('Add the slides');

        $this->publishedFile();
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$this->unit->id)
            ->assertSee('As published')->assertSee('Replace')->assertSee('Remove the slides')->assertSee('Download to check');
    }
}
