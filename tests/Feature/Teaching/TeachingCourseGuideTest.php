<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-10: the public course guide at /teaching/guide. */
class TeachingCourseGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_opens_the_guide_with_one_h1_and_a_title(): void
    {
        $response = $this->get('/teaching/guide');

        $response->assertOk();
        $html = $response->getContent();
        $this->assertSame(1, preg_match_all('/<h1[\s>]/', $html));
        $this->assertStringContainsString('<title>The autumn series as a course', $html);
        $response->assertSee('The autumn series as a course');
        $this->assertStringContainsString('aria-current="page">Course guide', $html);
    }

    public function test_the_four_credit_rows_and_the_total_of_130(): void
    {
        $response = $this->get('/teaching/guide');

        $response->assertSeeInOrder(['Europe', 'ECTS', '5 ECTS']);
        $response->assertSeeInOrder(['United Kingdom', 'CATS credits', '10 credits']);
        $response->assertSeeInOrder(['United States', 'Semester credit hours', 'About 2.5, offered as a 2 or 3 credit course']);
        $response->assertSeeInOrder(['Any system', 'Share of a full-time year', 'One twelfth of a year']);
        $response->assertSee('Workload: 130 hours');
        $this->assertMatchesRegularExpression('#<td><strong>Total</strong></td><td></td><td><strong>130</strong></td>#', $response->getContent());
    }

    public function test_the_subnav_has_the_six_sections_and_every_target_exists(): void
    {
        $html = $this->get('/teaching/guide')->getContent();

        foreach (['glance' => 'At a glance', 'semester' => 'The semester', 'workload' => 'Workload', 'essay' => 'The essay', 'credits' => 'Credits', 'roles' => 'Who does what'] as $id => $label) {
            $this->assertStringContainsString('<a href="#sec-'.$id.'">'.$label.'</a>', $html);
            $this->assertStringContainsString('id="sec-'.$id.'"', $html);
        }
        $this->assertStringNotContainsString('#sec-platform', $html);
    }

    public function test_the_learning_platform_parts_are_left_out(): void
    {
        $html = $this->get('/teaching/guide')->getContent();

        $this->assertStringNotContainsString('In your learning platform', $html);
        $this->assertStringNotContainsString('The link to your learning platform', $html);
        $this->assertStringNotContainsString('LTI', $html);
        $this->assertStringNotContainsString('Canvas', $html);
        $this->assertStringContainsString('Transcript, reading list and questions for every lecture', $html);
    }

    public function test_us_spelling_and_no_em_dash(): void
    {
        $html = $this->get('/teaching/guide')->getContent();

        $this->assertStringContainsString('Analyze the perspectives', $html);
        $this->assertStringNotContainsString('Analyse', $html);
        $this->assertStringNotContainsString('programme', $html);
        $this->assertStringNotContainsString('—', $html);
    }

    public function test_the_essay_link_goes_to_the_teaching_page_and_to_the_autumn_section_when_a_series_is_shown(): void
    {
        $html = $this->get('/teaching/guide')->getContent();

        $this->assertStringContainsString('<a href="'.url('/teaching').'">teaching library page</a>', $html);
        $this->assertStringNotContainsString('/teaching#sec-autumn', $html);

        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => now()->addMonth()->format('Y-m-d H:i:s')]);

        $html = $this->get('/teaching/guide')->getContent();
        $this->assertStringContainsString('<a href="'.url('/teaching').'#sec-autumn">teaching library page</a>', $html);
    }

    public function test_the_copy_button_needs_no_framework_and_the_details_hold_the_full_text(): void
    {
        $html = $this->get('/teaching/guide')->getContent();

        // The button is hidden until ern.js (plain script, no framework) finds clipboard support, and points to an element that exists.
        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-primary x-btn-sm" data-copy="course-text"[^>]*\bhidden>Copy the course description<\/button>/', $html);
        $this->assertStringContainsString('id="course-text"', $html);
        $this->assertStringNotContainsString('data-act="copycourse"', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $script = file_get_contents(public_path('js/ern.js'));
        $this->assertStringContainsString("document.querySelectorAll('[data-copy]')", $script);
        $this->assertStringContainsString('navigator.clipboard.writeText', $script);

        $this->assertMatchesRegularExpression('#<details[^>]*>\s*<summary>The course description as text</summary>\s*<pre[^>]*id="course-text"[^>]*>(.*?)</pre>#s', $html);
        preg_match('#<pre[^>]*id="course-text"[^>]*>(.*?)</pre>#s', $html, $m);
        $text = html_entity_decode($m[1], ENT_QUOTES);

        $this->assertStringStartsWith("Lecture Series (5 ECTS)\n\nCredits: 5 ECTS, an optional course\n", $text);
        $this->assertStringContainsString("Lectures: Six every autumn, one every two weeks\n", $text);
        $this->assertStringContainsString("Assessment: One essay that draws on the lectures and the topics of the speakers\n", $text);
        $this->assertStringContainsString("Workload (130 hours)\n- Six lectures, live or recorded: 12 hours\n- Preparation: the reading list of each lecture: 36 hours\n- A reflection note after each lecture: 12 hours\n- Six seminars at your university: 12 hours\n- The essay: reading, drafting, writing: 58 hours\n", $text);
        $this->assertStringContainsString("Essay\nAbout 3,000 words.", $text);
        $this->assertStringContainsString('- Own position: Reaches an evidence-informed view on where the field is heading.', $text);
        $this->assertStringContainsString("Learning objectives\nBy the end of this course, students will be able to:\n", $text);
        $objectives = substr($text, strpos($text, 'Learning objectives'));
        $this->assertSame(8, substr_count($objectives, "\n- "));
        $this->assertStringContainsString("\n- Analyze the perspectives", $objectives);
        $this->assertStringNotContainsString('learning platform', $text);
    }

    public function test_the_example_card_appears_only_when_a_ready_unit_exists(): void
    {
        $this->get('/teaching/guide')->assertDontSee('See one lecture');

        TeachingUnit::factory()->recordingOnly()->create(['title' => 'Only a recording']);
        $hidden = TeachingUnit::factory()->ready()->create(['title' => 'No permission unit']);
        $hidden->forceFill(['permission_recording' => false])->save();
        TeachingUnit::factory()->create(['title' => 'A draft unit']);
        // A withheld talk, written past the model so its save check cannot stop it, never counts.
        DB::table('teaching_units')->insert([
            'slug' => 'raw-withheld', 'title' => WithheldTalks::TITLES[0], 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'Governance', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/teaching/guide')->assertDontSee('See one lecture')->assertDontSee('Open the example unit')->assertDontSee('raw-withheld');

        $old = TeachingUnit::factory()->ready()->create(['title' => 'Older ready unit']);
        $new = TeachingUnit::factory()->ready()->create(['title' => 'Newer ready unit']);
        $old->forceFill(['published_at' => now()->subDays(10)])->save();
        $new->forceFill(['published_at' => now()->subDay()])->save();

        $response = $this->get('/teaching/guide');
        $response->assertSee('See one lecture')->assertSee('Open the example unit');
        $response->assertSee('href="'.url('teaching/'.$new->slug).'"', false);
        $response->assertDontSee('href="'.url('teaching/'.$old->slug).'"', false);
        $response->assertDontSee('teaching/'.$hidden->slug, false)->assertDontSee('raw-withheld');
    }

    public function test_the_library_page_still_works_and_the_unit_slug_guide_stays_reserved(): void
    {
        $this->get('/teaching')->assertOk();
        $this->assertContains('guide', TeachingUnit::RESERVED_SLUGS);
    }

    public function test_no_raw_output_in_the_view(): void
    {
        $this->assertStringNotContainsString('{!!', file_get_contents(resource_path('views/teaching/guide.blade.php')));
    }
}
