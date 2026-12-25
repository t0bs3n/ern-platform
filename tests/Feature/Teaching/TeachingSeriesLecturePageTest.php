<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-12: the permanent page of one lecture. All people and texts are invented. */
class TeachingSeriesLecturePageTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-09-08 14:00:00';

    /** @param  array<string, mixed>  $attrs */
    private function series(int $year = 2027, bool $published = true, array $attrs = []): LectureSeries
    {
        $factory = LectureSeries::factory();

        return ($published ? $factory->published() : $factory)->create(['year' => $year] + $attrs);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lecture(LectureSeries $series, int $n = 1, array $attrs = []): SeriesLecture
    {
        return SeriesLecture::factory()->create($attrs + ['lecture_series_id' => $series->id, 'number' => $n, 'starts_at' => self::START, 'minutes' => 45]);
    }

    private function page(int $year = 2027, int $n = 1): string
    {
        return $this->get('/teaching/series/'.$year.'/'.$n)->assertOk()->getContent();
    }

    /** @param  array<string, mixed>  $attrs */
    private function unit(bool $ready, array $attrs = []): TeachingUnit
    {
        $factory = $ready ? TeachingUnit::factory()->ready() : TeachingUnit::factory()->recordingOnly();

        return $factory->create($attrs + ['title' => 'A lecture on invented things', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk']);
    }

    public function test_guest_and_member_get_200_for_a_published_series(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-06-01 12:00');

        $this->page();
        $member = User::factory()->create();
        $this->actingAs($member)->get('/teaching/series/2027/1')->assertOk();
    }

    public function test_draft_series_answers_404_also_for_the_lecture_team(): void
    {
        $this->lecture($this->series(2027, false));
        $team = User::factory()->create();
        $team->giveRole(Role::LectureTeam);

        $this->get('/teaching/series/2027/1')->assertNotFound();
        $this->actingAs($team)->get('/teaching/series/2027/1')->assertNotFound();
    }

    public function test_unknown_year_and_unknown_number_answer_404(): void
    {
        $this->lecture($this->series());

        $this->get('/teaching/series/2028/1')->assertNotFound();
        $this->get('/teaching/series/2027/2')->assertNotFound();
        $this->get('/teaching/series/2027/0')->assertNotFound();
        $this->get('/teaching/series/2027/abc')->assertNotFound();
        $this->get('/teaching/series/2028/1.ics')->assertNotFound();
    }

    public function test_leading_zero_answers_404(): void
    {
        $this->lecture($this->series());

        $this->get('/teaching/series/2027/01')->assertNotFound();
    }

    public function test_a_series_past_the_60_days_still_has_its_pages(): void
    {
        $series = $this->series();
        $this->lecture($series);
        $this->travelTo('2029-01-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('Autumn series 2027', $html);
        // The section no longer shows it, so the breadcrumb is plain text.
        $this->assertStringNotContainsString('/teaching#sec-autumn', $html);
    }

    public function test_stage_upcoming_one_minute_before(): void
    {
        $this->lecture($this->series(), 1, ['questions' => "What is question one?\nWhat is question two?"]);
        $this->travelTo('2027-09-08 13:59:00');

        $html = $this->page();

        $this->assertStringContainsString('<li class="x-now" aria-current="step"><span>1</span>Upcoming</li>', $html);
        $this->assertStringContainsString('Before the lecture', $html);
        $this->assertStringContainsString('Questions to prepare.', $html);
        $this->assertStringContainsString('<li>What is question one?</li>', $html);
        $this->assertStringNotContainsString('The reading list follows', $html);
        $this->assertStringNotContainsString('The lecture is live now', $html);
    }

    public function test_upcoming_with_a_public_speaker_says_the_questions_follow(): void
    {
        $this->lecture($this->series(), 1, ['questions' => 'A hidden question?', 'public_speaker' => 'Ada Invented (example)']);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('They follow with the teaching materials.', $html);
        $this->assertStringNotContainsString('A hidden question?', $html);
    }

    public function test_stage_live_at_the_start_and_until_minutes_plus_29(): void
    {
        $this->lecture($this->series());

        foreach (['2027-09-08 14:00:00', '2027-09-08 15:14:00'] as $time) {
            $this->travelTo($time);
            $html = $this->page();
            $this->assertStringContainsString('<li class="x-done"><span>1</span>Upcoming</li>', $html);
            $this->assertStringContainsString('<li class="x-now" aria-current="step"><span>2</span>Live</li>', $html);
            $this->assertStringContainsString('The lecture is live now', $html);
            $this->assertStringContainsString('Watch it on ERN Live. No account is needed to watch.', $html);
            $this->assertStringContainsString('href="'.url('/live').'" class="btn btn-primary x-btn-sm">Watch on ERN Live', $html);
        }
    }

    public function test_stage_after_without_a_unit_at_minutes_plus_30(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-09-08 15:15:00');

        $html = $this->page();

        $this->assertStringContainsString('The recording appears on this page soon.', $html);
        $this->assertStringNotContainsString('aria-current="step"', $html);
        $this->assertSame(2, substr_count($html, 'class="x-done"'));
        $this->assertStringNotContainsString('The lecture is live now', $html);
    }

    public function test_stage_recording_shows_player_and_chapters_without_a_frame(): void
    {
        $unit = $this->unit(false, ['recording_minutes' => 40, 'chapters' => [[0, 'Start'], [600, 'The middle']]]);
        $this->lecture($this->series(), 1, ['teaching_unit_id' => $unit->id]);
        $this->travelTo('2027-09-09 10:00:00');

        $html = $this->page();

        $this->assertStringContainsString('<li class="x-now" aria-current="step"><span>3</span>Recording available</li>', $html);
        $this->assertStringContainsString('id="unit-player"', $html);
        $this->assertStringContainsString('data-unit-play hidden>Play here</button>', $html);
        $this->assertStringContainsString('Watch on YouTube', $html);
        $this->assertStringContainsString('The player comes from YouTube. It loads only when you start it', $html);
        $this->assertStringContainsString('data-t="600"', $html);
        $this->assertStringContainsString('The middle', $html);
        $this->assertStringNotContainsString('<iframe', $html);
    }

    public function test_stage_unit_shows_the_button_to_the_unit(): void
    {
        $unit = $this->unit(true);
        $this->lecture($this->series(), 1, ['teaching_unit_id' => $unit->id]);
        $this->travelTo('2027-09-09 10:00:00');

        $html = $this->page();

        $this->assertStringContainsString('<li class="x-now" aria-current="step"><span>4</span>Teaching unit ready</li>', $html);
        $this->assertStringContainsString('The teaching unit is ready', $html);
        $this->assertStringContainsString('href="'.url('/teaching/'.$unit->slug).'" class="btn btn-primary x-btn-sm">Open the teaching unit', $html);
        $this->assertStringNotContainsString('id="unit-player"', $html);
    }

    public function test_an_offline_draft_or_withdrawn_unit_is_never_shown(): void
    {
        $series = $this->series();
        $draft = $this->unit(true, ['title' => 'A secret draft unit']);
        $draft->forceFill(['status' => TeachingUnit::DRAFT])->save();
        $withdrawn = $this->unit(true, ['title' => 'A withdrawn unit']);
        $withdrawn->forceFill(['permission_recording' => false])->save();
        $this->lecture($series, 1, ['teaching_unit_id' => $draft->id]);
        $this->lecture($series, 2, ['teaching_unit_id' => $withdrawn->id]);
        $this->travelTo('2027-09-09 10:00:00');

        foreach ([[1, $draft], [2, $withdrawn]] as [$n, $unit]) {
            $html = $this->page(2027, $n);
            $this->assertStringContainsString('The recording appears on this page soon.', $html);
            $this->assertStringNotContainsString($unit->title, $html);
            $this->assertStringNotContainsString($unit->slug, $html);
            $this->assertStringNotContainsString('abcdefghijk', $html);
            $this->assertStringNotContainsString('id="unit-player"', $html);
        }
    }

    public function test_a_withheld_unit_inserted_with_a_raw_query_is_never_shown(): void
    {
        $phrase = WithheldTalks::TITLES[0];
        $unit = $this->unit(true, ['title' => 'A harmless title first']);
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => $phrase.': a withheld talk', 'slug' => 'withheld-raw-slug']);
        $this->lecture($this->series(), 1, ['teaching_unit_id' => $unit->id]);
        $this->travelTo('2027-09-09 10:00:00');

        $html = $this->page();

        $this->assertStringContainsString('The recording appears on this page soon.', $html);
        $this->assertStringNotContainsString($phrase, $html);
        $this->assertStringNotContainsString('withheld-raw-slug', $html);
        $this->assertStringNotContainsString('abcdefghijk', $html);
    }

    public function test_the_time_is_shown_in_the_series_zone_with_its_name(): void
    {
        // 20:00 UTC in September is 16:00 in New York.
        $series = $this->series(2027, true, ['timezone' => 'America/New_York']);
        $this->lecture($series, 1, ['starts_at' => '2027-09-08 20:00:00']);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('<strong>Wednesday 8 September 2027, 16:00 (New York time)</strong>', $html);
        $this->assertStringContainsString('About 45 minutes, then questions.', $html);
    }

    public function test_the_default_zone_reads_oslo_time(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-06-01 12:00');

        $this->assertStringContainsString('<strong>Wednesday 8 September 2027, 16:00 (Oslo time)</strong>', $this->page());
    }

    public function test_only_public_copies_are_read(): void
    {
        $series = $this->series();
        $this->lecture($series, 1, [
            'topic' => 'The internal topic', 'topic_description' => 'The topic description.',
            'public_title' => 'An invented public title', 'public_speaker' => 'Ada Invented (example)',
            'public_description' => 'The public description.', 'public_level' => 'Master',
        ]);
        $this->lecture($series, 2, ['topic' => 'Only a topic here', 'topic_description' => 'Only a topic description.']);
        $this->travelTo('2027-06-01 12:00');

        $one = $this->page(2027, 1);
        $this->assertStringContainsString('<h1 style="margin:.25rem 0 .5rem">An invented public title</h1>', $one);
        $this->assertStringContainsString('Ada Invented (example)', $one);
        $this->assertStringContainsString('<p>The public description.</p>', $one);
        $this->assertStringNotContainsString('The internal topic', $one);
        $this->assertStringNotContainsString('The topic description.', $one);
        $this->assertStringContainsString('<dt>Level</dt><dd>Master</dd>', $one);

        $two = $this->page(2027, 2);
        $this->assertStringContainsString('>Only a topic here</h1>', $two);
        $this->assertStringContainsString('Speaker to be announced', $two);
        $this->assertStringContainsString('<p>Only a topic description.</p>', $two);
        $this->assertStringContainsString('<dt>Level</dt><dd>Bachelor and Master</dd>', $two);
        $this->assertStringContainsString('<dt>Prerequisites</dt><dd>None</dd>', $two);
    }

    public function test_lecture_n_of_n_and_breadcrumbs(): void
    {
        $series = $this->series();
        $this->lecture($series, 1);
        $this->lecture($series, 2);
        $this->lecture($series, 3);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page(2027, 2);

        $this->assertStringContainsString('Autumn series 2027 · Lecture 2 of 3', $html);
        $this->assertStringContainsString('<a href="'.url('/teaching').'">Teaching library</a>', $html);
        $this->assertStringContainsString('<a href="'.url('/teaching').'#sec-autumn">Autumn series 2027</a>', $html);
        $this->assertStringContainsString('<li aria-current="page">Lecture 2</li>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/teaching/series/2027/2').'">', $html);
    }

    public function test_copy_link_button_is_hidden_and_the_address_is_text(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('<span id="lecture-link">'.url('/teaching/series/2027/1').'</span>', $html);
        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-outline x-btn-sm" data-copy="lecture-link" data-copied="The link is copied\." data-blocked="Copying is blocked here\. Select the text and copy it\." hidden>Copy the link<\/button>/', $html);
        $this->assertStringContainsString('The link is permanent. Share it with students now, it still works when the recording is up.', $html);
        $this->assertStringContainsString('>Add to calendar</a>', $html); // R3-13: the link that R3-12 left out
    }

    public function test_how_to_take_part_has_the_four_rows(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        foreach (['<dt>Watch</dt>', '<dt>Ask a question</dt>', '<dt>With a class</dt>', '<dt>Afterwards</dt>'] as $row) {
            $this->assertStringContainsString($row, $html);
        }
        $this->assertStringContainsString('<a class="x-u" href="'.url('/teaching/guide').'">course guide</a>', $html);
    }

    public function test_team_text_is_escaped_on_the_page(): void
    {
        $series = $this->series();
        $this->lecture($series, 1, [
            'topic' => '<script>alert(1)</script>', 'topic_description' => '<b>bold</b>', 'questions' => '<u>q</u>',
            'public_speaker' => '<i>speaker</i>', 'public_level' => '<s>level</s>',
            'public_title' => '<em>title</em>', 'public_description' => '<mark>described</mark>',
        ]);
        // An open slot shows its questions: they are escaped too.
        $this->lecture($series, 2, ['questions' => '<u>q</u>', 'topic' => '<script>alert(1)</script>']);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        foreach (['<script>alert(1)', '<b>bold</b>', '<i>speaker</i>', '<s>level</s>', '<em>title</em>', '<mark>described</mark>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('&lt;em&gt;title&lt;/em&gt;', $html);
        $open = $this->page(2027, 2);
        $this->assertStringNotContainsString('<u>q</u>', $open);
        $this->assertStringContainsString('&lt;u&gt;q&lt;/u&gt;', $open);
        $this->assertStringNotContainsString('<script>alert(1)', $open);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $open);
    }

    public function test_exactly_one_h1_and_no_iframe_or_external_script(): void
    {
        $this->lecture($this->series());
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        $this->assertStringNotContainsString('<iframe', $html);
        preg_match_all('#<script[^>]+src="([^"]+)"#', $html, $found);
        foreach ($found[1] as $src) {
            $this->assertStringStartsWith(url('/'), $src);
        }
    }

    public function test_the_page_is_not_cached_in_public(): void
    {
        $this->lecture($this->series());
        $cache = (string) $this->get('/teaching/series/2027/1')->headers->get('Cache-Control');

        $this->assertStringNotContainsString('public', $cache);
        $this->assertStringNotContainsString('max-age', $cache);
    }
}
