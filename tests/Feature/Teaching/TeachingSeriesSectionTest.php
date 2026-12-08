<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-12: the autumn series section on the Teaching page. All people and texts are invented. */
class TeachingSeriesSectionTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attrs */
    private function series(int $year, bool $published = true, array $attrs = []): LectureSeries
    {
        $factory = LectureSeries::factory();

        return ($published ? $factory->published() : $factory)->create(['year' => $year] + $attrs);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lecture(LectureSeries $series, int $n, string $startsAt, array $attrs = []): SeriesLecture
    {
        return SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => $n, 'starts_at' => $startsAt] + $attrs);
    }

    private function page(): string
    {
        return $this->get('/teaching')->assertOk()->getContent();
    }

    public function test_a_draft_series_is_never_shown(): void
    {
        $series = $this->series(2027, false);
        $this->lecture($series, 1, '2027-09-08 14:00:00');
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringNotContainsString('sec-autumn', $html);
        $this->assertStringNotContainsString('Autumn series 2027', $html);
    }

    public function test_no_series_hides_the_section_the_hero_button_and_the_two_ways_cards(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('Browse teaching units', $html);
        $this->assertStringNotContainsString('Two ways to use it', $html);
        $this->assertStringNotContainsString('Follow the autumn series', $html);
        $this->assertStringNotContainsString('sec-autumn', $html);
        $this->assertStringNotContainsString('Autumn series', $html);
    }

    public function test_a_published_series_shows_year_note_lectures_and_buttons(): void
    {
        $series = $this->series(2027, true, ['schedule_note' => 'Invented Wednesdays, live']);
        $this->lecture($series, 2, '2027-09-22 14:00:00', ['topic' => 'Second invented topic']);
        $this->lecture($series, 1, '2027-09-08 14:00:00', ['topic' => 'First invented topic']);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('<section id="sec-autumn" class="x-anchor">', $html);
        $this->assertStringContainsString('Autumn series 2027</h2>', $html);
        $this->assertStringContainsString('Invented Wednesdays, live', $html);
        $this->assertStringContainsString('For bachelor and master students.', $html);
        $this->assertStringContainsString('href="'.url('/teaching/guide').'" class="btn btn-outline x-btn-sm">Run it as a course: the guide', $html);
        $this->assertStringContainsString('href="'.url('/events?kind=Lecture').'" class="btn btn-outline x-btn-sm">Dates in the calendar', $html);
        $this->assertStringContainsString('class="btn btn-outline btn-lg">Autumn series 2027</a>', $html);
        $this->assertStringContainsString('Two ways to use it', $html);
        $this->assertStringContainsString('Follow the autumn series', $html);
        $this->assertStringContainsString('Lecture 1 · Wednesday 8 September 2027', $html);
        $this->assertStringContainsString('Lecture 2 · Wednesday 22 September 2027', $html);
        $this->assertLessThan(strpos($html, 'Second invented topic'), strpos($html, 'First invented topic'));
        $this->assertStringContainsString('href="'.url('/teaching/series/2027/1').'"', $html);
        $this->assertStringContainsString('Live lecture scheduled', $html);
        $this->assertStringNotContainsString('Dates, topics and questions are examples', $html);
    }

    public function test_the_series_stays_60_days_after_its_last_lecture_then_the_next_one_shows(): void
    {
        $a = $this->series(2027);
        $this->lecture($a, 1, '2027-11-17 15:00:00');
        $b = $this->series(2028);
        $this->lecture($b, 1, '2028-09-06 14:00:00');

        $this->travelTo('2028-01-15 12:00');
        $this->assertStringContainsString('Autumn series 2027</h2>', $this->page());

        $this->travelTo('2028-01-17 12:00');
        $html = $this->page();
        $this->assertStringContainsString('Autumn series 2028</h2>', $html);
        $this->assertStringNotContainsString('Autumn series 2027', $html);
    }

    public function test_a_draft_newer_series_does_not_replace_the_published_one(): void
    {
        $a = $this->series(2027);
        $this->lecture($a, 1, '2027-11-17 15:00:00');
        $b = $this->series(2028, false);
        $this->lecture($b, 1, '2028-09-06 14:00:00');
        $this->travelTo('2027-12-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('Autumn series 2027</h2>', $html);
        $this->assertStringNotContainsString('Autumn series 2028', $html);
    }

    public function test_a_published_series_without_lectures_left_is_not_shown(): void
    {
        $a = $this->series(2027);
        $this->lecture($a, 1, '2027-11-17 15:00:00');
        $this->series(2028);
        $this->travelTo('2028-06-01 12:00');

        $this->assertStringNotContainsString('sec-autumn', $this->page());
    }

    public function test_an_open_slot_shows_the_topic_speaker_to_be_announced_and_the_questions(): void
    {
        $series = $this->series(2027);
        $this->lecture($series, 1, '2027-09-08 14:00:00', ['topic' => 'Invented evidence topic', 'questions' => "What is a question one?\nWhat is a question two?"]);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('Invented evidence topic', $html);
        $this->assertStringContainsString('Speaker to be announced', $html);
        $this->assertStringContainsString('<summary>Questions to discuss</summary>', $html);
        $this->assertStringContainsString('<li>What is a question one?</li>', $html);
        $this->assertStringContainsString('<li>What is a question two?</li>', $html);
        $this->assertStringNotContainsString('Questions to discuss follow with the teaching materials.', $html);
    }

    public function test_an_open_slot_without_questions_has_no_details(): void
    {
        $series = $this->series(2027);
        $this->lecture($series, 1, '2027-09-08 14:00:00', ['questions' => null]);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringNotContainsString('Questions to discuss', $html);
    }

    public function test_a_public_speaker_shows_title_speaker_and_the_follow_line(): void
    {
        $series = $this->series(2027);
        $this->lecture($series, 1, '2027-09-08 14:00:00', [
            'topic' => 'The internal topic', 'questions' => 'A hidden question?',
            'public_title' => 'An invented public title', 'public_speaker' => 'Ada Invented, Example University (example)',
        ]);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('An invented public title', $html);
        $this->assertStringNotContainsString('The internal topic', $html);
        $this->assertStringContainsString('Ada Invented, Example University (example)', $html);
        $this->assertStringContainsString('Questions to discuss follow with the teaching materials.', $html);
        $this->assertStringNotContainsString('A hidden question?', $html);
    }

    public function test_the_list_date_is_the_day_in_the_series_zone(): void
    {
        // 09:00 on 8 September in Auckland (UTC+12) is 21:00 on 7 September in UTC.
        $series = $this->series(2027, true, ['timezone' => 'Pacific/Auckland']);
        $this->lecture($series, 1, '2027-09-07 21:00:00');
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertStringContainsString('Lecture 1 · Wednesday 8 September 2027', $html);
        $this->assertStringNotContainsString('Tuesday 7 September 2027', $html);
    }

    public function test_the_tag_follows_the_stage(): void
    {
        $series = $this->series(2027);
        $recording = TeachingUnit::factory()->recordingOnly()->create(['title' => 'An invented recording unit']);
        $ready = TeachingUnit::factory()->ready()->create(['title' => 'An invented ready unit']);
        $this->lecture($series, 1, '2027-09-01 14:00:00', ['teaching_unit_id' => $recording->id]);
        $this->lecture($series, 2, '2027-09-02 14:00:00', ['teaching_unit_id' => $ready->id]);
        $this->lecture($series, 3, '2027-09-03 14:00:00');
        $this->lecture($series, 4, '2027-09-10 14:00:00');
        // A past lecture linked to a unit that is not public gets no tag.
        $hidden = TeachingUnit::factory()->ready()->create(['title' => 'An invented hidden unit']);
        $hidden->forceFill(['permission_recording' => false])->save();
        $this->lecture($series, 5, '2027-09-04 14:00:00', ['teaching_unit_id' => $hidden->id]);
        $this->travelTo('2027-09-10 14:10:00');

        $html = $this->page();
        $html = substr($html, (int) strpos($html, 'id="sec-autumn"'));

        foreach (['Recording available', 'Live', 'Teaching unit ready'] as $label) {
            $this->assertSame(1, preg_match_all('#class="x-tag">(?:<svg.*?</svg>\s*)?'.$label.'</span>#s', $html), $label);
        }
        $this->assertStringNotContainsString('Live lecture scheduled', $html);
    }

    public function test_the_across_card_is_hidden_without_lines_and_has_no_examples_sentence(): void
    {
        $series = $this->series(2027, true, ['across_questions' => null]);
        $this->lecture($series, 1, '2027-09-08 14:00:00');
        $this->travelTo('2027-06-01 12:00');
        $this->assertStringNotContainsString('Across the series', $this->page());

        $series->forceFill(['across_questions' => "Where do two speakers agree?\nWhich claim is weakest?"])->save();
        $html = $this->page();
        $this->assertStringContainsString('Across the series: questions for the essay', $html);
        $this->assertStringContainsString('<li>Where do two speakers agree?</li>', $html);
        $this->assertStringNotContainsString('are examples', $html);
    }

    public function test_team_text_is_escaped_in_the_section(): void
    {
        $series = $this->series(2027, true, ['schedule_note' => '<b>note</b>', 'across_questions' => '<i>across</i>']);
        $this->lecture($series, 1, '2027-09-08 14:00:00', ['topic' => '<script>alert(1)</script>', 'questions' => '<u>q</u>']);
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        foreach (['<script>alert(1)', '<b>note</b>', '<i>across</i>', '<u>q</u>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;note&lt;/b&gt;', $html);
    }

    public function test_the_guide_links_to_sec_autumn_only_when_a_series_is_shown(): void
    {
        $this->assertStringNotContainsString('#sec-autumn', $this->get('/teaching/guide')->getContent());

        $series = $this->series(2027);
        $this->lecture($series, 1, '2027-09-08 14:00:00');
        $this->travelTo('2027-06-01 12:00');

        $this->assertStringContainsString(url('/teaching').'#sec-autumn', $this->get('/teaching/guide')->getContent());
    }

    public function test_still_one_h1_and_no_frame_or_external_script(): void
    {
        $series = $this->series(2027);
        $this->lecture($series, 1, '2027-09-08 14:00:00');
        $this->travelTo('2027-06-01 12:00');

        $html = $this->page();

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        $this->assertStringNotContainsString('<iframe', $html);
        preg_match_all('#<script[^>]+src="([^"]+)"#', $html, $found);
        foreach ($found[1] as $src) {
            $this->assertStringStartsWith(url('/'), $src);
        }
    }
}
