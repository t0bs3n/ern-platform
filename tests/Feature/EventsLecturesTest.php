<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-13: the lectures of published series in the events list, the feed and the start page. Invented data. */
class EventsLecturesTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attrs */
    private function series(int $year = 2027, bool $published = true, array $attrs = []): LectureSeries
    {
        $factory = LectureSeries::factory();

        return ($published ? $factory->published() : $factory)->create(['year' => $year] + $attrs);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lecture(LectureSeries $series, int $n = 1, string $start = '2027-09-08 14:00:00', array $attrs = []): SeriesLecture
    {
        return SeriesLecture::factory()->create($attrs + ['lecture_series_id' => $series->id, 'number' => $n, 'starts_at' => $start, 'minutes' => 45, 'topic' => 'An invented topic '.$n]);
    }

    public function test_the_events_list_holds_the_lectures_of_published_series_with_their_links(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $series = $this->series();
        $this->lecture($series, 1, '2027-09-08 14:00:00', ['public_title' => 'An invented public title']);
        $this->lecture($series, 2, '2027-09-15 14:00:00');

        $this->get('/events')->assertOk()
            ->assertSee('Lecture 1: An invented public title')
            ->assertSee('Lecture 2: An invented topic 2')
            ->assertSee('Wednesday 8 September 2027, 16:00 to 17:15 (Oslo time)')
            ->assertSee('Live on ERN Live')
            ->assertSee('href="'.url('/teaching/series/2027/2').'"', false)
            ->assertSeeInOrder(['Lecture 1:', 'Lecture 2:']);
    }

    public function test_no_lecture_of_a_draft_series_appears_in_the_list_the_feed_or_the_start_page(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $this->lecture($this->series(2027, false), 1, '2027-09-08 14:00:00', ['topic' => 'A secret draft topic']);

        foreach (['/events', '/events.ics', '/'] as $address) {
            $this->get($address)->assertOk()->assertDontSee('A secret draft topic')->assertDontSee('Lecture 1:');
        }
    }

    public function test_a_series_set_back_to_draft_leaves_the_calendar(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $series = $this->series();
        $this->lecture($series);
        $this->get('/events')->assertSee('Lecture 1:');
        $this->get('/events.ics')->assertSee('Lecture 1:');

        $series->forceFill(['status' => LectureSeries::DRAFT])->save();

        $this->get('/events')->assertDontSee('Lecture 1:');
        $this->get('/events.ics')->assertDontSee('Lecture 1:');
    }

    public function test_the_lecture_filter_shows_series_lectures_and_editor_lectures(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $this->lecture($this->series());
        Event::create(['title' => 'A hand-made lecture', 'kind' => 'Lecture', 'date' => '2027-07-01', 'all_day' => true, 'timezone' => 'Europe/Oslo']);
        Event::create(['title' => 'A hand-made meeting', 'kind' => 'Association', 'date' => '2027-07-02', 'all_day' => true, 'timezone' => 'Europe/Oslo']);

        $this->get('/events?kind=Lecture')->assertOk()
            ->assertSee('Lecture 1: An invented topic 1')
            ->assertSee('A hand-made lecture')
            ->assertDontSee('A hand-made meeting');
        $this->get('/events?kind=Association')->assertDontSee('Lecture 1:');
    }

    public function test_lectures_in_the_events_feed_carry_the_series_zone(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $this->lecture($this->series(2027, true, ['timezone' => 'America/New_York']));

        $ics = $this->get('/events.ics')->assertOk()->getContent();

        $this->assertStringContainsString('TZID:America/New_York', $ics);
        $this->assertStringContainsString('DTSTART;TZID=America/New_York:20270908T100000', $ics);
        $this->assertStringContainsString('DTEND;TZID=America/New_York:20270908T111500', $ics);
        $this->assertStringContainsString('SUMMARY:Lecture 1: An invented topic 1', $ics);
    }

    public function test_a_lecture_stays_listed_until_its_live_time_is_over(): void
    {
        $this->lecture($this->series());

        $this->travelTo('2027-09-08 15:00:00'); // started, 45 minutes plus 30 are not over (until 15:15 UTC)
        $this->get('/events')->assertSee('Lecture 1:');

        $this->travelTo('2027-09-08 15:16:00');
        $this->get('/events')->assertDontSee('Lecture 1:');
    }

    public function test_the_list_shows_no_speaker_and_escapes_the_title(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $this->lecture($this->series(), 1, '2027-09-08 14:00:00', [
            'public_title' => '<b>Bold</b> & "quoted"',
            'public_speaker' => 'Ada Example, Invented University (example)',
        ]);

        $this->get('/events')->assertOk()
            ->assertDontSee('Ada Example')
            ->assertDontSee('<b>Bold</b>', false)
            ->assertSee('&lt;b&gt;Bold&lt;/b&gt; &amp; &quot;quoted&quot;', false);
    }

    public function test_the_start_page_shows_the_lectures_in_coming_up(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $this->lecture($this->series());

        $this->get('/')->assertOk()->assertSee('Lecture 1: An invented topic 1');
    }
}
