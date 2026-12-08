<?php

namespace Tests\Feature\Teaching;

use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\Package;
use App\Teaching\UnitSlides;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** R3-09: the "Teaching materials" section of the unit page and the single-file downloads. All people and texts are invented. */
class TeachingMaterialsTest extends TestCase
{
    use MakesPackageUnits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function page(TeachingUnit $unit): string
    {
        return $this->get('/teaching/'.$unit->slug)->assertOk()->getContent();
    }

    private function fileUrl(TeachingUnit $unit, string $name): string
    {
        return '/teaching/'.$unit->slug.'/files/'.$name;
    }

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['a file' => ['files/teacher-guide.md'], 'the zip' => ['package.zip']];
    }

    public function test_the_unit_page_has_the_button_and_the_materials_section(): void
    {
        $unit = $this->unit();
        $html = $this->page($unit);

        $this->assertStringContainsString('<a href="#materials" class="btn btn-primary">Get teaching materials</a>', $html);
        $this->assertStringContainsString('<section class="x-card x-subdetail x-anchor" id="materials"', $html);
        $this->assertStringContainsString('<h2 id="materials-h"', $html);
        $this->assertStringContainsString('>Teaching materials</h2>', $html);
        $this->assertStringContainsString('Links and downloads are all you need.', $html);
        $this->assertStringNotContainsStringIgnoringCase('learning platform', $html);
        $this->assertStringContainsString('6 files: guide, handout, worksheet, slides, transcript, reading list · Version 1.0 · The ERN guide, handout and worksheet may be adapted.', $html);
        $this->assertStringContainsString('href="'.url('/teaching/'.$unit->slug.'/package.zip').'" class="btn btn-primary x-btn-sm">Download the whole package</a>', $html);
        $this->assertStringNotContainsString('>Close<', $html);
    }

    public function test_the_section_lists_the_rows_per_status(): void
    {
        $ready = $this->unit();
        $html = $this->page($ready);
        foreach (['Teacher guide', 'Student handout with questions and prompts', 'Worksheet for the activity', 'Slides of the speaker', 'Transcript', 'Reading list'] as $label) {
            $this->assertStringContainsString($label.' <small class="x-muted">', $html);
        }
        $this->assertStringContainsString('Slides of the speaker <small class="x-muted">Not part of this unit</small>', $html);
        $this->assertStringContainsString('Text and BibTeX', $html);
        $this->assertStringNotContainsString('In preparation', $html);
        $this->assertSame(6, substr_count($html, '>Look inside<'));

        $recording = $this->unit([], false);
        $html = $this->page($recording);
        $this->assertStringContainsString('<strong>This unit is in preparation.</strong> The recording, the transcript and the reading list are ready. The guide, the handout and the worksheet follow.', $html);
        $this->assertStringContainsString('3 of 6 files ready: recording, transcript, reading list', $html);
        $this->assertSame(4, substr_count($html, 'In preparation</span>'));
        $this->assertStringNotContainsString('Download the whole package', $html);
        $this->assertStringNotContainsString('/files/teacher-guide.md', $html);
        $this->assertStringContainsString('/files/transcript.txt', $html);
        $this->assertStringContainsString('/files/reading-list.txt', $html);

        $quiet = $this->unit(['transcript' => null], false);
        $html = $this->page($quiet);
        $this->assertStringContainsString('The recording and the reading list are ready. The guide, the handout and the worksheet follow.', $html);
        $this->assertStringContainsString('2 of 6 files ready: recording, reading list', $html);
        $this->assertStringNotContainsString('files/transcript.txt', $html);
    }

    public function test_real_slides_show_their_type_and_no_look_inside(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pptx');
        $html = $this->page($unit);

        $this->assertStringContainsString('Slides of the speaker <small class="x-muted">PowerPoint</small>', $html);
        $this->assertStringContainsString('/files/slides.pptx', $html);
        $this->assertStringNotContainsString('/files/slides.md', $html);
        $this->assertSame(5, substr_count($html, '>Look inside<'));
        $this->assertStringContainsString('6 files: guide, handout, worksheet, slides, transcript, reading list', $html);
    }

    public function test_look_inside_escapes_what_people_wrote(): void
    {
        $unit = $this->unit(['activity' => 'Sort <b>ten</b> cards & "think"']);
        $publication = Publication::factory()->create(['title' => 'Study & "more"']);
        $unit->publications()->attach($publication->id, ['position' => 1]);
        $html = $this->page($unit);

        $this->assertStringContainsString('<pre class="x-cite x-pre x-filetext" tabindex="0">', $html);
        $this->assertStringContainsString('Sort ten cards &amp; &quot;think&quot;', $html);
        $this->assertStringContainsString('Study &amp; &quot;more&quot;', $html);
        $this->assertStringNotContainsString('<b>ten</b>', $html);
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/teaching/partials/materials.blade.php')));
    }

    public function test_a_script_in_a_title_is_not_carried_to_the_page_or_the_files(): void
    {
        $unit = $this->unit(['title' => 'T <script>alert(1)</script> x']);
        $html = $this->page($unit);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        $text = $this->get($this->fileUrl($unit, 'teacher-guide.md'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>', $text);
    }

    public function test_the_copy_buttons_are_hidden_and_the_text_stays_available_without_scripts(): void
    {
        $unit = $this->unit();
        $html = $this->page($unit);

        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-outline x-btn-sm" data-copy="unit-questions" data-copied="Questions and prompts are copied\." data-blocked="Copying is blocked here\. Select the questions and copy them\." hidden>Copy questions and prompts<\/button>/', $html);
        $this->assertMatchesRegularExpression('/data-copy="unit-link" data-copied="The link is copied\." data-blocked="Copying is blocked here\." hidden>Copy the link for students<\/button>/', $html);
        $this->assertStringContainsString('<span id="unit-link" hidden>'.url('/teaching/'.$unit->slug).'</span>', $html);
        $this->assertStringContainsString('<summary>Questions and prompts as text</summary>', $html);
        $this->assertStringContainsString('<pre id="unit-questions"', $html);
        $this->assertStringContainsString("Before the lecture\n- Which invented claim is strongest?", $html);
    }

    public function test_the_unit_page_reads_no_slides_path_and_no_draft(): void
    {
        $unit = $this->unit(['draft' => ['title' => 'Draft only title', 'slides_path' => 'teaching/units/1/draft-secret.pdf', 'slides_ext' => 'pdf']]);
        $this->withSlides($unit, 'pdf');
        $selects = [];
        DB::listen(function ($query) use (&$selects): void {
            if (str_contains($query->sql, 'teaching_units')) {
                $selects[] = $query->sql;
            }
        });
        $html = $this->page($unit);

        $this->assertNotEmpty($selects);
        foreach ($selects as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            foreach (['draft', 'slides_path', 'permissions_', 'permission_withdrawn'] as $column) {
                $this->assertStringNotContainsString($column, $sql);
            }
        }
        $this->assertStringNotContainsString('Draft only title', $html);
        $this->assertStringNotContainsString('draft-secret', $html);
        $this->assertStringNotContainsString('slides-', $html);
    }

    public function test_a_text_file_has_the_download_headers(): void
    {
        $unit = $this->unit();
        $response = $this->get($this->fileUrl($unit, 'teacher-guide.md'))->assertOk();

        $this->assertStringStartsWith('text/plain; charset=utf-8', (string) $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="ern-unit-'.rtrim(substr($unit->slug, 0, 30), '-').'-teacher-guide.md"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(UnitSlides::DOWNLOAD_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('# A lecture on invented things', $response->getContent());
        $this->assertSame(Package::files($unit)[1]['text'], $response->getContent());
    }

    public function test_every_listed_file_downloads(): void
    {
        $unit = $this->unit();
        foreach (['teacher-guide.md', 'student-handout.md', 'worksheet.md', 'slides.md', 'transcript.txt', 'reading-list.txt'] as $name) {
            $this->get($this->fileUrl($unit, $name))->assertOk()->assertHeader('Content-Disposition');
        }
    }

    public function test_unknown_file_names_answer_404(): void
    {
        $unit = $this->unit();
        foreach (['unknown.md', 'teacher-guide.md.php', 'teacher-guide.MD', '..%2Fteacher-guide.md', 'slides.exe', 'slides.zip', 'slides', 'x/teacher-guide.md', 'transcript.md', 'reading-list.md', 'worksheet.txt'] as $name) {
            $this->get('/teaching/'.$unit->slug.'/files/'.$name)->assertNotFound();
        }
        $this->get('/teaching/'.$unit->slug.'/files/')->assertNotFound();
    }

    public function test_the_readme_has_no_single_download(): void
    {
        $unit = $this->unit();

        $this->get($this->fileUrl($unit, 'README.md'))->assertNotFound();
        $this->get($this->fileUrl($unit, 'readme.md'))->assertNotFound();
        $this->assertStringNotContainsString('README', $this->page($unit));
    }

    public function test_the_transcript_file_is_a_404_when_there_is_no_transcript(): void
    {
        $unit = $this->unit(['transcript' => null]);

        $this->get($this->fileUrl($unit, 'transcript.txt'))->assertNotFound();
        $this->get($this->fileUrl($unit, 'reading-list.txt'))->assertOk();
    }

    public function test_the_slides_download_streams_the_published_file(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pdf', "%PDF-1.4\nthe published slides\n");
        $response = $this->get($this->fileUrl($unit, 'slides.pdf'))->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="ern-unit-'.rtrim(substr($unit->slug, 0, 30), '-').'-slides.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(UnitSlides::DOWNLOAD_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertSame("%PDF-1.4\nthe published slides\n", $response->streamedContent());
        $this->assertStringNotContainsString('slides-', (string) $response->headers->get('Content-Disposition'));
        // With real slides, the note is not a download any more.
        $this->get($this->fileUrl($unit, 'slides.md'))->assertNotFound();
        $this->get($this->fileUrl($unit, 'slides.pptx'))->assertNotFound();
    }

    public function test_the_slides_answer_404_when_the_share_is_off_even_with_a_file(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pdf', share: false);

        $this->get($this->fileUrl($unit, 'slides.pdf'))->assertNotFound();
        $this->get($this->fileUrl($unit, 'slides.md'))->assertOk();
    }

    public function test_draft_slides_are_never_served(): void
    {
        $unit = $this->unit();
        $draftPath = 'teaching/units/'.$unit->id.'/slides-'.str_repeat('d', 40).'.pdf';
        Storage::disk('local')->put($draftPath, 'UNREVIEWED DRAFT SLIDES');
        $unit->forceFill(['permission_slides_share' => true, 'draft' => ['slides_path' => $draftPath, 'slides_ext' => 'pdf']])->save();

        // The unit has only a draft file: no slides at all.
        $this->get($this->fileUrl($unit, 'slides.pdf'))->assertNotFound();
        $this->get($this->fileUrl($unit, 'slides.md'))->assertOk();

        // With a published file as well, the published one is served, never the draft one.
        $published = $this->withSlides($unit->fresh(), 'pdf', 'PUBLISHED SLIDES');
        $unit->fresh()->forceFill(['draft' => ['slides_path' => $draftPath, 'slides_ext' => 'pdf']])->save();
        $response = $this->get($this->fileUrl($unit, 'slides.pdf'))->assertOk();
        $this->assertSame('PUBLISHED SLIDES', $response->streamedContent());
        $this->assertNotSame($published, $draftPath);

        $zip = $this->get('/teaching/'.$unit->slug.'/package.zip')->assertOk();
        $this->assertStringNotContainsString('UNREVIEWED', (string) file_get_contents($zip->baseResponse->getFile()->getPathname()));
    }

    public function test_a_path_of_another_unit_or_a_wrong_path_answers_404(): void
    {
        $unit = $this->unit();
        $other = $this->unit(['title' => 'Another lecture on invented things']);
        $foreign = 'teaching/units/'.$other->id.'/slides-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($foreign, "%PDF-1.4\nforeign");

        foreach ([$foreign, '../../../.env', 'teaching/units/'.$unit->id.'/../'.$other->id.'/slides-'.str_repeat('a', 40).'.pdf', 'teaching/units/'.$unit->id.'/slides-short.pdf', 'public/x.pdf', '/etc/passwd'] as $path) {
            $unit->forceFill(['slides_path' => $path, 'slides_ext' => 'pdf', 'permission_slides_share' => true])->save();
            $this->get($this->fileUrl($unit, 'slides.pdf'))->assertNotFound();
        }
        // A path whose type differs from the stored type.
        $mine = 'teaching/units/'.$unit->id.'/slides-'.str_repeat('b', 40).'.pdf';
        Storage::disk('local')->put($mine, 'x');
        $unit->forceFill(['slides_path' => $mine, 'slides_ext' => 'pptx', 'permission_slides_share' => true])->save();
        $this->get($this->fileUrl($unit, 'slides.pptx'))->assertNotFound();
    }

    public function test_slides_with_the_permission_but_no_file_answer_404_and_are_reported(): void
    {
        $unit = $this->unit();
        $path = $this->withSlides($unit, 'pdf');
        Storage::disk('local')->delete($path);
        Exceptions::fake();

        $this->get($this->fileUrl($unit, 'slides.pdf'))->assertNotFound();
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'slides file of teaching unit '.$unit->id));
        $this->assertStringContainsString('/files/slides.pdf', $this->page($unit), 'The page cannot see the disk and still lists the file.');
        // The note is offered instead.
        $this->get($this->fileUrl($unit, 'slides.md'))->assertOk();
    }

    public function test_the_guide_file_answers_404_while_the_unit_is_in_preparation(): void
    {
        $unit = $this->unit([], false);

        foreach (['teacher-guide.md', 'student-handout.md', 'worksheet.md', 'slides.md'] as $name) {
            $this->get($this->fileUrl($unit, $name))->assertNotFound();
        }
        $this->get($this->fileUrl($unit, 'transcript.txt'))->assertOk();
        $this->get($this->fileUrl($unit, 'reading-list.txt'))->assertOk();
    }

    #[DataProvider('addresses')]
    public function test_a_draft_answers_404(string $tail): void
    {
        $unit = $this->unit(['status' => TeachingUnit::DRAFT]);

        $this->get('/teaching/'.$unit->slug.'/'.$tail)->assertNotFound();
    }

    #[DataProvider('addresses')]
    public function test_an_offline_unit_answers_404(string $tail): void
    {
        $unit = $this->unit(['status' => TeachingUnit::DRAFT, 'permission_recording' => false]);
        $unit->forceFill(['permission_withdrawn_at' => now()])->save();

        $this->get('/teaching/'.$unit->slug.'/'.$tail)->assertNotFound();
    }

    #[DataProvider('addresses')]
    public function test_a_withheld_unit_inserted_with_a_raw_query_answers_404(string $tail): void
    {
        foreach (WithheldTalks::TITLES as $i => $title) {
            DB::table('teaching_units')->insert([
                'slug' => 'raw-'.$i, 'title' => $title.': a subtitle', 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'T', 'level' => 'Master',
                'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'activity' => 'Raw activity', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $content = (string) $this->get('/teaching/raw-'.$i.'/'.$tail)->assertNotFound()->getContent();
            $this->assertStringNotContainsString('Raw activity', $content);
        }
    }

    #[DataProvider('addresses')]
    public function test_a_unit_without_the_recording_permission_answers_404(string $tail): void
    {
        $unit = $this->unit(['permission_recording' => false]);

        $this->get('/teaching/'.$unit->slug.'/'.$tail)->assertNotFound();
    }

    #[DataProvider('addresses')]
    public function test_a_unit_answers_404_right_after_a_withdrawal(string $tail): void
    {
        $unit = $this->unit();
        $this->withSlides($unit);
        $this->get('/teaching/'.$unit->slug.'/'.$tail)->assertOk();

        $unit->forceFill(['permission_recording' => false, 'permission_withdrawn_at' => now()])->save();

        $this->get('/teaching/'.$unit->slug.'/'.$tail)->assertNotFound();
        $this->get($this->fileUrl($unit, 'slides.pdf'))->assertNotFound();
    }

    #[DataProvider('addresses')]
    public function test_an_unknown_unit_and_a_reserved_word_answer_404(string $tail): void
    {
        $this->get('/teaching/does-not-exist/'.$tail)->assertNotFound();
        $this->get('/teaching/guide/'.$tail)->assertNotFound();
        $this->get('/teaching/series/'.$tail)->assertNotFound();
    }

    public function test_a_guest_and_a_member_get_the_same_file(): void
    {
        $unit = $this->unit();
        $guest = $this->get($this->fileUrl($unit, 'worksheet.md'))->assertOk();
        $member = $this->actingAs(User::factory()->create())->get($this->fileUrl($unit, 'worksheet.md'))->assertOk();

        $this->assertSame($guest->getContent(), $member->getContent());
        $this->assertSame($guest->headers->get('Content-Disposition'), $member->headers->get('Content-Disposition'));
        $this->assertSame($guest->headers->get('Cache-Control'), $member->headers->get('Cache-Control'));
    }

    public function test_no_cookie_is_set_on_200_404_and_429(): void
    {
        $unit = $this->unit();
        $url = $this->fileUrl($unit, 'worksheet.md');

        $this->assertCount(0, $this->get($url)->assertOk()->headers->getCookies());
        $this->assertCount(0, $this->actingAs(User::factory()->create())->get($url)->assertOk()->headers->getCookies());
        $this->assertCount(0, $this->get($this->fileUrl($unit, 'nothing.md'))->assertNotFound()->headers->getCookies());
        $this->assertCount(0, $this->get('/teaching/does-not-exist/files/worksheet.md')->assertNotFound()->headers->getCookies());

        RateLimiter::clear('x');
        for ($i = 0; $i < 60; $i++) {
            $this->get($url);
        }
        $limited = $this->get($url)->assertStatus(429);
        $this->assertCount(0, $limited->headers->getCookies());
        $this->assertStringNotContainsString('XSRF-TOKEN', (string) $limited->headers);
        $this->assertStringNotContainsString('laravel_session', (string) $limited->headers);
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_the_files_are_limited_to_sixty_a_minute_from_one_network(): void
    {
        $unit = $this->unit();
        $url = $this->fileUrl($unit, 'worksheet.md');

        for ($i = 0; $i < 60; $i++) {
            $this->get($url)->assertOk();
        }
        $this->get($url)->assertStatus(429);
        // Another network is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get($url)->assertOk();
    }

    public function test_nothing_is_logged_or_stored_by_a_download(): void
    {
        $unit = $this->unit();
        $before = [DB::table('teaching_log')->count(), DB::table('sessions')->count()];

        $this->get($this->fileUrl($unit, 'worksheet.md'))->assertOk();

        $this->assertSame($before, [DB::table('teaching_log')->count(), DB::table('sessions')->count()]);
    }
}
