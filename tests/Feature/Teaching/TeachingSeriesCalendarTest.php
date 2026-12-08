<?php

namespace Tests\Feature\Teaching;

use App\Calendar\IcsWriter;
use App\Enums\Role;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-13: the calendar file of one lecture. All people and texts are invented. */
class TeachingSeriesCalendarTest extends TestCase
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

    private function file(int $year = 2027, int $n = 1): string
    {
        return $this->get('/teaching/series/'.$year.'/'.$n.'.ics')->assertOk()->getContent();
    }

    /** @return list<string> the lines of a file with every folded line joined */
    private function lines(string $ics): array
    {
        return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
    }

    public function test_the_lecture_file_is_valid_with_one_entry_in_the_series_zone(): void
    {
        $lecture = $this->lecture($this->series(), 1, ['public_title' => 'An invented public title']);

        $response = $this->get('/teaching/series/2027/1.ics')->assertOk();
        $ics = $response->getContent();

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($ics, 'END:VEVENT'));
        $this->assertStringContainsString("BEGIN:VTIMEZONE\r\nTZID:Europe/Oslo", $ics);
        $this->assertStringContainsString("\r\nDTSTART;TZID=Europe/Oslo:20270908T160000\r\n", $ics);
        $this->assertStringContainsString("\r\nDTEND;TZID=Europe/Oslo:20270908T171500\r\n", $ics);
        $this->assertStringContainsString("\r\nSUMMARY:Lecture 1: An invented public title\r\n", $ics);
        $this->assertStringContainsString("\r\nLOCATION:Live on ERN Live\r\n", $ics);
        $this->assertStringContainsString("\r\nURL:".url('/teaching/series/2027/1')."\r\n", $ics);
        $this->assertStringContainsString('UID:series-lecture-'.$lecture->id.'@'.IcsWriter::host()."\r\n", $ics);
        $this->assertStringNotContainsString('X-WR-CALNAME', $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics), 'only CRLF line ends');
        $this->assertTrue(mb_check_encoding($ics, 'UTF-8'));
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertSame('text/calendar; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="ern-lecture-2027-1.ics"', $response->headers->get('Content-Disposition'));
    }

    public function test_a_series_in_another_zone_carries_its_own_tzid(): void
    {
        $this->lecture($this->series(2027, true, ['timezone' => 'America/New_York']));

        $ics = $this->file();

        $this->assertStringContainsString("BEGIN:VTIMEZONE\r\nTZID:America/New_York", $ics);
        $this->assertStringContainsString("\r\nDTSTART;TZID=America/New_York:20270908T100000\r\n", $ics);
        $this->assertStringContainsString('TZOFFSETTO:-0400', $ics);
        $this->assertStringNotContainsString('Europe/Oslo', $ics);
    }

    public function test_lectures_on_both_sides_of_the_clock_change_keep_their_local_time(): void
    {
        $series = $this->series();
        $this->lecture($series, 1, ['starts_at' => '2027-09-08 14:00:00']);
        $this->lecture($series, 2, ['starts_at' => '2027-11-17 15:00:00']);

        $first = $this->file(2027, 1);
        $second = $this->file(2027, 2);

        $this->assertStringContainsString('DTSTART;TZID=Europe/Oslo:20270908T160000', $first);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Oslo:20271117T160000', $second);
        foreach ([$first, $second] as $ics) {
            $this->assertStringContainsString('TZOFFSETTO:+0200', $ics);
            $this->assertStringContainsString('TZOFFSETTO:+0100', $ics);
        }
    }

    public function test_the_file_sets_no_cookie(): void
    {
        $this->lecture($this->series());

        $this->assertCount(0, $this->get('/teaching/series/2027/1.ics')->assertOk()->headers->getCookies());

        $member = User::factory()->create();
        $this->assertCount(0, $this->actingAs($member)->get('/teaching/series/2027/1.ics')->assertOk()->headers->getCookies());
    }

    public function test_a_title_with_a_control_character_a_comma_and_a_semicolon_gives_a_valid_file(): void
    {
        $lecture = $this->lecture($this->series());
        $lecture->forceFill(['topic' => "Bell\x07 and tab\x0B, comma; semi\u{0085}colon \\ slash\nsecond line"])->save();

        $ics = $this->file();

        $this->assertStringContainsString('SUMMARY:Lecture 1: Bell and tab\, comma\; semicolon \\\\ slash\nsecond line', implode("\r\n", $this->lines($ics)));
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', str_replace("\r\n", '', $ics)));
        $this->assertStringNotContainsString("\u{0085}", $ics);
        $this->assertSame(1, substr_count(implode("\n", $this->lines($ics)), "\nSUMMARY:"));
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
    }

    public function test_a_long_title_is_folded_without_splitting_characters(): void
    {
        $title = str_repeat('Ärger über Öl ', 12);
        $lecture = $this->lecture($this->series());
        $lecture->forceFill(['topic' => $title])->save();

        $ics = $this->file();

        $this->assertTrue(mb_check_encoding($ics, 'UTF-8'));
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertGreaterThan(1, substr_count($ics, "\r\n ")); // folded
        $this->assertContains('SUMMARY:Lecture 1: '.$title, $this->lines($ics));
    }

    public function test_the_file_holds_no_speaker_and_no_proposal_text(): void
    {
        $this->lecture($this->series(), 1, [
            'public_title' => 'An invented public title',
            'public_speaker' => 'Ada Example, Invented University (example)',
            'public_description' => 'An invented description.',
            'questions' => "An invented question\nAnother one",
        ]);

        $ics = $this->file();

        $this->assertStringNotContainsString('Ada Example', $ics);
        $this->assertStringNotContainsString('(example)', $ics);
        $this->assertStringNotContainsString('An invented description', $ics);
        $this->assertStringNotContainsString('An invented question', $ics);
        foreach (['ORGANIZER', 'ATTENDEE', 'DESCRIPTION'] as $property) {
            $this->assertStringNotContainsString($property, $ics);
        }
    }

    public function test_the_title_follows_the_published_copy(): void
    {
        $lecture = $this->lecture($this->series(), 1, ['topic' => 'The invented working topic']);
        $this->assertStringContainsString('SUMMARY:Lecture 1: The invented working topic', $this->file());

        $lecture->forceFill(['public_title' => 'The invented final title'])->save();
        $ics = $this->file();

        $this->assertStringContainsString('SUMMARY:Lecture 1: The invented final title', $ics);
        $this->assertStringNotContainsString('working topic', $ics);
    }

    public function test_a_draft_series_answers_404_also_for_the_lecture_team(): void
    {
        $this->lecture($this->series(2027, false));
        $team = User::factory()->create();
        $team->giveRole(Role::LectureTeam);

        $this->get('/teaching/series/2027/1.ics')->assertNotFound();
        $this->actingAs($team)->get('/teaching/series/2027/1.ics')->assertNotFound();
    }

    public function test_unknown_year_number_and_leading_zero_answer_404(): void
    {
        $this->lecture($this->series());

        foreach (['2028/1', '2027/2', '2027/0', '2027/01', '2027/abc'] as $address) {
            $this->get('/teaching/series/'.$address.'.ics')->assertNotFound();
        }
        $this->get('/teaching/series/2027/1.ICS')->assertNotFound();
    }

    public function test_the_uid_is_the_same_in_the_lecture_file_and_the_events_feed(): void
    {
        $this->travelTo('2027-06-01 12:00');
        $lecture = $this->lecture($this->series());

        $uid = 'UID:series-lecture-'.$lecture->id.'@'.IcsWriter::host()."\r\n";

        $this->assertStringContainsString($uid, $this->file());
        $this->assertStringContainsString($uid, $this->get('/events.ics')->assertOk()->getContent());
    }

    public function test_the_lecture_page_offers_add_to_calendar_while_upcoming_and_live_only(): void
    {
        $this->lecture($this->series());
        $link = 'href="'.route('teaching.series.calendar', [2027, 1]).'"';

        $this->travelTo('2027-06-01 12:00');
        $this->get('/teaching/series/2027/1')->assertOk()->assertSee('Add to calendar')->assertSee($link, false);

        $this->travelTo('2027-09-08 14:30:00'); // live
        $this->get('/teaching/series/2027/1')->assertOk()->assertSee('Add to calendar');

        $this->travelTo('2027-09-08 15:30:00'); // after the live stage
        $this->get('/teaching/series/2027/1')->assertOk()->assertDontSee('Add to calendar');
    }

    public function test_the_file_is_not_cached_in_public(): void
    {
        $this->lecture($this->series());

        $control = (string) $this->get('/teaching/series/2027/1.ics')->assertOk()->headers->get('Cache-Control');

        $this->assertStringNotContainsString('public', $control);
        $this->assertDoesNotMatchRegularExpression('/max-age=[1-9]/', $control);
    }
}
