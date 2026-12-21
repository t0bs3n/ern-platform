<?php

namespace Tests\Feature;

use App\Calendar\IcsWriter;
use App\Models\Conference;
use App\Models\Event;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R6-13: "Add to calendar" for one entry of /events, and its file `/events/{entry}.ics`. Every event, conference and lecture is
 * invented. Time is pinned to 1 June 2027, 12:00 UTC.
 */
class EventsEntryCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-06-01 12:00:00', 'UTC'));
    }

    private function event(string $title, string $date, ?string $start = '14:00', ?string $end = '16:00', string $zone = 'Europe/Oslo'): Event
    {
        return Event::create([
            'title' => $title, 'kind' => 'Association', 'date' => $date, 'all_day' => $start === null,
            'starts_at' => $start ? CarbonImmutable::parse($date.' '.$start, $zone)->utc() : null,
            'ends_at' => $end ? CarbonImmutable::parse($date.' '.$end, $zone)->utc() : null,
            'timezone' => $zone, 'place' => 'On Zoom',
        ]);
    }

    private function conference(array $attributes = []): Conference
    {
        return Conference::factory()->create($attributes + [
            'slug' => 'exconf-cal', 'name' => 'EXCONF-CAL', 'status' => Conference::UPCOMING,
            'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
            'key_dates' => [['label' => 'Abstract deadline', 'date' => '2027-07-15'], ['label' => 'Decisions', 'date' => '2027-08-30']],
        ]);
    }

    /** The lines of a file with every folded line joined. @return list<string> */
    private function lines(string $ics): array
    {
        return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
    }

    /** The VEVENT block of the given uid in the feed, with folded lines joined. @return list<string> */
    private function feedEvent(string $uid): array
    {
        $lines = $this->lines($this->get('/events.ics')->assertOk()->getContent());
        $start = array_search('UID:'.$uid.'@'.IcsWriter::host(), $lines, true);
        $this->assertIsInt($start, 'the feed holds '.$uid);

        return $lines;
    }

    public function test_the_file_of_an_event_is_valid_in_its_zone_with_the_uid_of_the_feed(): void
    {
        $event = $this->event("General Assembly\x07, with commas; and semicolons (example)", '2027-09-16');
        $uid = 'event-'.$event->id;

        $response = $this->get('/events/'.$uid.'.ics')->assertOk();
        $ics = $response->getContent();
        $lines = $this->lines($ics);

        $this->assertSame('text/calendar; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="ern-'.$uid.'.ics"', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($ics, 'END:VEVENT'));
        $this->assertStringNotContainsString('X-WR-CALNAME', $ics);
        $this->assertStringContainsString("BEGIN:VTIMEZONE\r\nTZID:Europe/Oslo", $ics);
        $this->assertContains('DTSTART;TZID=Europe/Oslo:20270916T140000', $lines);
        $this->assertContains('DTEND;TZID=Europe/Oslo:20270916T160000', $lines);
        $this->assertContains('SUMMARY:General Assembly\, with commas\; and semicolons (example)', $lines);
        $this->assertStringNotContainsString("\x07", $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics), 'only CRLF line ends');
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }

        // The same UID as in the subscribed feed, so a calendar app does not show the event twice.
        $this->assertContains('UID:'.$uid.'@'.IcsWriter::host(), $lines);
        $this->assertContains('UID:'.$uid.'@'.IcsWriter::host(), $this->feedEvent($uid));
    }

    public function test_the_files_of_a_conference_and_its_key_dates(): void
    {
        $this->conference();

        $days = $this->lines($this->get('/events/conference-exconf-cal.ics')->assertOk()->getContent());
        $this->assertContains('DTSTART;VALUE=DATE:20271109', $days);
        $this->assertContains('DTEND;VALUE=DATE:20271112', $days);
        $this->assertContains('UID:conference-exconf-cal@'.IcsWriter::host(), $days);

        $deadline = $this->lines($this->get('/events/conference-exconf-cal-date-1.ics')->assertOk()->getContent());
        $this->assertContains('DTSTART;VALUE=DATE:20270715', $deadline);
        $this->assertContains('SUMMARY:EXCONF-CAL: abstract deadline', $deadline);
        $this->assertContains('UID:conference-exconf-cal-date-1@'.IcsWriter::host(), $deadline);
        $this->feedEvent('conference-exconf-cal-date-2');
        $this->get('/events/conference-exconf-cal-date-2.ics')->assertOk();
    }

    public function test_unknown_past_and_draft_entries_answer_404(): void
    {
        $past = $this->event('An old meeting (example)', '2027-05-20');
        $this->conference(['slug' => 'exconf-draft', 'name' => 'EXCONF-DRAFT', 'status' => Conference::DRAFT]);
        $this->conference(['slug' => 'exconf-gone', 'name' => 'EXCONF-GONE', 'status' => Conference::PAST]);
        // An upcoming conference whose first key date is over: that date is gone, the later one stays.
        $this->conference(['slug' => 'exconf-early', 'name' => 'EXCONF-EARLY', 'key_dates' => [['label' => 'Early call', 'date' => '2027-05-15'], ['label' => 'Decisions', 'date' => '2027-08-30']]]);
        $this->get('/events/conference-exconf-early-date-2.ics')->assertOk();
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2027-09-08 14:00:00', 'minutes' => 45]);

        foreach (['event-999999', 'event-'.$past->id, 'conference-exconf-draft', 'conference-exconf-draft-date-1', 'conference-exconf-gone',
            'conference-nothing', 'conference-exconf-early-date-1', 'series-lecture-'.$lecture->id, 'event-0'] as $uid) {
            $this->get('/events/'.$uid.'.ics')->assertNotFound();
        }
        // Outside the address pattern: no route at all.
        $this->get('/events/Event-1.ics')->assertNotFound();
        $this->get('/events/'.str_repeat('a', 121).'.ics')->assertNotFound();
    }

    public function test_the_file_sets_no_cookie(): void
    {
        $event = $this->event('A meeting (example)', '2027-09-16');

        $ok = $this->get('/events/event-'.$event->id.'.ics')->assertOk();
        $this->assertNull($ok->headers->get('Set-Cookie'));
        $this->assertSame([], $ok->headers->getCookies());

        $missing = $this->get('/events/event-999999.ics')->assertNotFound();
        $this->assertSame([], $missing->headers->getCookies());
    }

    public function test_sixty_files_a_minute_per_network(): void
    {
        $event = $this->event('A meeting (example)', '2027-09-16');
        $address = '/events/event-'.$event->id.'.ics';

        for ($i = 0; $i < 60; $i++) {
            $this->get($address)->assertOk();
        }
        $this->get($address)->assertStatus(429);
        $this->get('/events/event-999999.ics')->assertStatus(429);

        // Another network still gets its file; after a minute the first one does again.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get($address)->assertOk();
        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get($address)->assertOk();
    }

    public function test_every_row_has_the_button_and_a_lecture_links_to_its_own_file(): void
    {
        $event = $this->event('A <b>meeting</b> (example)', '2027-09-16');
        $this->conference();
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2, 'starts_at' => '2027-09-08 14:00:00', 'minutes' => 45, 'public_title' => 'An invented lecture title']);

        $page = $this->get('/events')->assertOk()->getContent();

        $this->assertSame(5, substr_count($page, '>Add to calendar</a>'), 'one button per row: event, lecture, two key dates, conference');
        $this->assertSame(substr_count($page, '<li class="x-item"'), substr_count($page, '>Add to calendar</a>'));
        $this->assertStringContainsString('href="'.url('/events/event-'.$event->id.'.ics').'" aria-label="Add A &lt;b&gt;meeting&lt;/b&gt; (example) to my calendar"', $page);
        $this->assertStringContainsString('href="'.url('/events/conference-exconf-cal.ics').'" aria-label="Add EXCONF-CAL: An invented conference theme to my calendar"', $page);
        $this->assertStringContainsString('href="'.url('/events/conference-exconf-cal-date-1.ics').'"', $page);
        $this->assertStringContainsString('href="'.url('/teaching/series/2027/2.ics').'" aria-label="Add Lecture 2: An invented lecture title to my calendar"', $page);
        $this->assertStringNotContainsString('/events/series-lecture-', $page);
        $this->assertSame(1, substr_count($page, '<h1'));

        $this->get('/teaching/series/2027/2.ics')->assertOk();
    }
}
