<?php

namespace Tests\Feature\Teaching;

use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\Package;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/** R3-08: the teacher guide of a unit. All people and texts are invented. */
class TeachingGuidePageTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attrs */
    private function unit(array $attrs = [], bool $ready = true): TeachingUnit
    {
        $forced = array_intersect_key($attrs, array_flip(['published_at', 'status', 'permission_recording', 'draft', 'permission_slides_share', 'permission_slides_adapt', 'slides_ext']));
        $factory = $ready ? TeachingUnit::factory()->ready() : TeachingUnit::factory()->recordingOnly();
        $unit = $factory->create(array_diff_key($attrs, $forced) + ['title' => 'A lecture on invented things', 'recording_minutes' => 15]);
        if ($forced !== []) {
            $unit->forceFill($forced)->save();
        }

        return $unit;
    }

    private function guide(TeachingUnit $unit, string $query = ''): string
    {
        return $this->get('/teaching/'.$unit->slug.'/teacher-guide'.$query)->assertOk()->getContent();
    }

    public function test_the_page_has_one_h1_a_title_and_the_sections(): void
    {
        $unit = $this->unit(['speaker_line' => 'Ada Invented, Example (example)', 'activity' => 'Sort ten invented cards.']);
        $html = $this->guide($unit);

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        $this->assertStringContainsString('<h1>A lecture on invented things</h1>', $html);
        $this->assertMatchesRegularExpression('#<title>\s*Teacher guide: A lecture on invented things#', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/teaching/'.$unit->slug.'/teacher-guide').'">', $html);
        foreach (['Class plan', 'Before the class', 'Activity', 'Tips for the discussion', 'Optional assessment', 'What you may do with the materials', 'Sort ten invented cards.'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('href="'.url('/teaching/guide').'#sec-essay"', $html);
        $this->assertStringNotContainsString('in preparation</strong>', $html);
        $cache = (string) $this->get('/teaching/'.$unit->slug.'/teacher-guide')->headers->get('Cache-Control');
        $this->assertStringNotContainsString('public', $cache);
    }

    public function test_the_tab_on_the_student_page_now_works(): void
    {
        $unit = $this->unit();
        $html = $this->get('/teaching/'.$unit->slug)->assertOk()->getContent();
        $this->assertStringContainsString('href="'.url('/teaching/'.$unit->slug.'/teacher-guide').'">Teacher guide</a>', $html);

        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk();
        $guide = $this->guide($unit);
        $this->assertMatchesRegularExpression('#aria-current="page">Teacher guide</a>#', $guide);
        $this->assertStringContainsString('href="'.url('/teaching/'.$unit->slug).'">Student materials</a>', $guide);
    }

    public function test_the_length_chips_are_links_and_the_default_is_sixty(): void
    {
        $unit = $this->unit();
        $html = $this->guide($unit);
        foreach (['45', '60', '90'] as $m) {
            $this->assertStringContainsString('href="'.url('/teaching/'.$unit->slug.'/teacher-guide').'?plan='.$m.'"', $html);
        }
        $this->assertSame(1, preg_match_all('/class="x-chip" href="[^"]*" aria-current="page"/', $html));
        $this->assertMatchesRegularExpression('#\?plan=60"\s+aria-current="page">60 minutes#', $html);

        $html45 = $this->guide($unit, '?plan=45');
        $this->assertMatchesRegularExpression('#\?plan=45"\s+aria-current="page">45 minutes#', $html45);
        $this->assertStringContainsString('Discuss two seminar questions', $html45);
    }

    public function test_an_unknown_plan_gives_sixty(): void
    {
        $unit = $this->unit();
        $default = $this->guide($unit);
        foreach (['?plan=120', '?plan=', '?plan[]=45', '?plan=%3Cscript%3E'] as $query) {
            $html = $this->guide($unit, $query);
            $this->assertMatchesRegularExpression('#\?plan=60"\s+aria-current="page">#', $html, $query);
            $this->assertStringContainsString('Discuss the seminar questions in groups', $html);
            $this->assertStringNotContainsString('<script>', $html);
        }
        $this->assertStringContainsString('Discuss the seminar questions in groups', $default);
    }

    public function test_the_plan_rows_follow_the_recording_and_a_long_one_falls_back(): void
    {
        $short = $this->unit(['recording_minutes' => 15]);
        $html = $this->guide($short, '?plan=60');
        $this->assertStringContainsString('<th scope="row" style="white-space:nowrap;color:inherit">25 min</th><td>Discuss the seminar questions in groups</td>', $html);
        $this->assertStringContainsString('The recording runs 15 minutes and is used in full.', $html);

        $long = $this->unit(['title' => 'A very long invented lecture', 'recording_minutes' => 90]);
        foreach (['60', '90'] as $m) {
            $html = $this->guide($long, '?plan='.$m);
            $this->assertStringContainsString('Students watch the full lecture (90 minutes)', $html);
            $this->assertStringContainsString('A short version of the activity', $html);
            $this->assertDoesNotMatchRegularExpression('/>(-\d+|0) min</', $html);
        }
    }

    public function test_the_checklist_has_labeled_checkboxes_and_counts_published_readings(): void
    {
        $unit = $this->unit(['recording_minutes' => 40]);
        $html = $this->guide($unit);
        $this->assertStringContainsString('Watch the recording once (40 minutes)', $html);
        $this->assertStringNotContainsString('>Read the ', $html);
        $this->assertSame(5 - 1, preg_match_all('/<label class="x-check" for="ck-\d+"><input type="checkbox" id="ck-\d+">/', $html));

        $unit->publications()->attach(Publication::factory()->create()->id, ['position' => 1]);
        // A hidden publication never counts.
        $unit->publications()->attach(Publication::factory()->hidden()->create()->id, ['position' => 2]);
        $html = $this->guide($unit);
        $this->assertStringContainsString('Read the 1 essential reading<', $html);
        $this->assertSame(5, preg_match_all('/<label class="x-check" for="ck-\d+"><input type="checkbox" id="ck-\d+">/', $html));
        $this->assertStringNotContainsString('name="', substr($html, strpos($html, 'Before the class')));
    }

    public function test_the_slide_lines_follow_the_permissions(): void
    {
        $none = $this->unit();
        $this->assertStringContainsString('The slides of the speaker are not part of this unit.', $this->guide($none));

        $share = $this->unit(['title' => 'Share unit', 'permission_slides_share' => true, 'slides_ext' => 'pdf']);
        $html = $this->guide($share);
        $this->assertStringContainsString('Use them in class. Changes need the consent of the speaker.', $html);
        $this->assertStringNotContainsString('You may adapt them', $html);

        $adapt = $this->unit(['title' => 'Adapt unit', 'permission_slides_share' => true, 'permission_slides_adapt' => true, 'slides_ext' => 'pdf']);
        $html = $this->guide($adapt);
        $this->assertStringContainsString('You may adapt them for your class.', $html);
        $this->assertStringContainsString('Show it or link to it. Do not upload it elsewhere.', $html);
        $this->assertStringContainsString('Free to adapt, with a reference to the ERN Teaching library.', $html);

        // A raw row that ticks "adapt" without "share" is not treated as shared.
        $raw = $this->unit(['title' => 'Raw unit', 'permission_slides_share' => false, 'permission_slides_adapt' => true]);
        $this->assertStringContainsString('The slides of the speaker are not part of this unit.', $this->guide($raw));
    }

    public function test_the_site_and_the_package_say_the_same_about_the_slides(): void
    {
        Storage::fake('local');
        $none = 'The slides of the speaker are not part of this unit.';
        $may = 'You may adapt them for your class.';
        $use = 'Use them in class. Changes need the consent of the speaker.';
        $cases = [
            'file and sharing' => [['permission_slides_share' => true, 'permission_slides_adapt' => true, 'slides_ext' => 'pdf'], true, $may],
            'sharing but no file' => [['permission_slides_share' => true, 'permission_slides_adapt' => true, 'slides_ext' => null], false, $none],
            'no sharing' => [['permission_slides_share' => false, 'permission_slides_adapt' => false, 'slides_ext' => 'pdf'], true, $none],
            'share without adapt' => [['permission_slides_share' => true, 'permission_slides_adapt' => false, 'slides_ext' => 'pdf'], true, $use],
        ];
        foreach ($cases as $name => [$attrs, $withFile, $line]) {
            $unit = $this->unit(['title' => 'Unit '.$name] + $attrs);
            if ($withFile) {
                // A real published file, so that the download sees what a visitor would get.
                $path = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.pdf';
                Storage::disk('local')->put($path, "%PDF-1.4\ninvented slides\n");
                $unit->forceFill(['slides_path' => $path])->save();
            }
            $fact = 'Slides: '.($line === $none ? $line : lcfirst($line));
            $files = [];
            foreach (Package::files($unit->fresh()) as $f) {
                $files[$f['name']] = $f;
            }
            $this->assertStringContainsString($line, $this->guide($unit), $name.': site');
            $this->assertStringContainsString($fact, (string) $files['README.md']['text'], $name.': package');
            $this->assertStringContainsString($fact, (string) $files['teacher-guide.md']['text'], $name.': package guide');
            $this->assertSame($line === $none, array_key_exists('slides.md', $files), $name.': slides note');

            // The real downloads say the same as the page. README.md has no single download: it is read from the zip.
            $download = $this->get('/teaching/'.$unit->slug.'/files/teacher-guide.md')->assertOk()->getContent();
            $this->assertStringContainsString($fact, $download, $name.': download teacher-guide.md');
            $this->get('/teaching/'.$unit->slug.'/files/README.md')->assertNotFound();

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($this->get('/teaching/'.$unit->slug.'/package.zip')->assertOk()->baseResponse->getFile()->getPathname(), ZipArchive::RDONLY) === true, $name.': zip');
            $folder = Package::folder($unit->slug);
            $this->assertStringContainsString($fact, (string) $zip->getFromName($folder.'/README.md'), $name.': zip README.md');
            $this->assertStringContainsString($fact, (string) $zip->getFromName($folder.'/teacher-guide.md'), $name.': zip teacher-guide.md');
            $zip->close();
        }
    }

    public function test_a_unit_in_preparation_shows_the_notice_and_still_the_guide(): void
    {
        $html = $this->guide($this->unit(['transcript' => '0:05 Welcome.'], false));
        $this->assertStringContainsString('The teacher guide for this unit is in preparation', $html);
        $this->assertStringContainsString('The recording, the transcript and the reading list are ready. What you see below is the standard guide.', $html);
        $this->assertStringContainsString('Class plan', $html);
        $this->assertStringContainsString('The recording and the reading list are ready. What', $this->guide($this->unit(['transcript' => null], false)));
    }

    public function test_a_guest_member_and_ready_unit_see_the_same_page_without_the_notice(): void
    {
        $unit = $this->unit();
        $guest = $this->guide($unit);
        $member = User::factory()->create();
        $memberHtml = (string) $this->actingAs($member)->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk()->getContent();
        $article = fn (string $html): string => substr($html, (int) strpos($html, '<h1'), (int) strpos($html, '</main>') - (int) strpos($html, '<h1'));
        $this->assertSame($article($guest), $article($memberHtml));
        $this->assertStringContainsString('Class plan', $memberHtml);
        $this->assertStringNotContainsString('in preparation</strong>', $guest);
    }

    public function test_a_draft_and_an_offline_unit_answer_404(): void
    {
        $draft = TeachingUnit::factory()->create(['title' => 'A draft unit']);
        $this->get('/teaching/'.$draft->slug.'/teacher-guide')->assertNotFound();

        $offline = $this->unit();
        $offline->forceFill(['status' => TeachingUnit::DRAFT])->save();
        $this->get('/teaching/'.$offline->slug.'/teacher-guide')->assertNotFound()->assertDontSee('A lecture on invented things');
    }

    public function test_no_recording_permission_answers_404_right_after_a_withdrawal(): void
    {
        $unit = $this->unit();
        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk();

        $unit->forceFill(['permission_recording' => false, 'permission_withdrawn_at' => now()])->save();

        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertNotFound();
    }

    public function test_withheld_units_inserted_with_a_raw_query_answer_404(): void
    {
        foreach (WithheldTalks::TITLES as $i => $title) {
            foreach (['raw-'.$i => $title, 'raw-sub-'.$i => $title.': a subtitle'] as $slug => $t) {
                DB::table('teaching_units')->insert([
                    'slug' => $slug, 'title' => $t, 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'Withheld topic', 'level' => 'Master',
                    'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'activity' => 'Raw activity', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $content = (string) $this->get('/teaching/'.$slug.'/teacher-guide')->assertNotFound()->getContent();
                $this->assertStringNotContainsString('Raw Speaker', $content);
                $this->assertStringNotContainsString('Raw activity', $content);
                $this->assertStringNotContainsString($title, $content);
            }
        }
    }

    public function test_reserved_unknown_upper_case_and_too_long_addresses_answer_404(): void
    {
        foreach (['guide', 'propose', 'my-lectures', 'series'] as $word) {
            DB::table('teaching_units')->insert([
                'slug' => $word, 'title' => 'Raw '.$word, 'speaker_line' => 'Raw (example)', 'topic' => 'T', 'level' => 'Master',
                'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->get('/teaching/'.$word.'/teacher-guide')->assertNotFound();
        }
        $this->get('/teaching/does-not-exist/teacher-guide')->assertNotFound();
        $this->get('/teaching/'.str_repeat('a', 91).'/teacher-guide')->assertNotFound();

        $unit = $this->unit();
        $this->get('/teaching/'.strtoupper($unit->slug).'/teacher-guide')->assertNotFound();
    }

    public function test_a_unit_with_a_slug_that_starts_with_guide_opens(): void
    {
        $unit = $this->unit(['title' => 'Guide two']);
        DB::table('teaching_units')->where('id', $unit->id)->update(['slug' => 'guide-2']);
        $this->get('/teaching/guide-2/teacher-guide')->assertOk()->assertSee('Guide two');
    }

    public function test_text_from_people_is_escaped_and_draft_values_never_show(): void
    {
        $unit = $this->unit([
            'title' => 'T <script>alert(1)</script>',
            'speaker_line' => 'S <b>x</b> (example)',
            'activity' => 'Do <img src=x onerror=1> now',
            'topic' => 'Topic <i>x</i>',
            'draft' => ['title' => 'Draft only title', 'activity' => 'Draft only activity'],
        ]);
        $html = $this->guide($unit);

        foreach (['<script>alert(1)</script>', '<b>x</b>', '<img src=x', '<i>x</i>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('Do &lt;img src=x onerror=1&gt; now', $html);
        $this->assertStringNotContainsString('Draft only', $html);
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/teaching/teacher-guide.blade.php')));
    }

    public function test_the_page_never_shows_slide_paths_or_permission_details(): void
    {
        $unit = $this->unit(['permission_slides_share' => true]);
        $unit->forceFill(['slides_path' => 'private/teaching/secret-path.pdf', 'permissions_source' => 'paper'])->save();
        $selects = [];
        DB::listen(function ($query) use (&$selects): void {
            if (str_contains($query->sql, 'teaching_units')) {
                $selects[] = $query->sql;
            }
        });
        $html = $this->guide($unit);
        $this->assertNotEmpty($selects);
        foreach ($selects as $sql) {
            $this->assertStringNotContainsString('*', $sql, 'The page reads only the columns it shows.');
            foreach (['draft', 'slides_path', 'transcript', 'permissions_'] as $column) {
                $this->assertStringNotContainsString($column, $sql);
            }
        }
        $this->assertStringNotContainsString('secret-path', $html);
        $this->assertStringNotContainsString('paper', strtolower(substr($html, strpos($html, 'What you may do'))));
    }
}
