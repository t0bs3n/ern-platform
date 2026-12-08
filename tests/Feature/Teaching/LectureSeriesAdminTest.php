<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-11: the autumn program in the Teaching tab: series, lectures, publishing. */
class LectureSeriesAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    /** @param  array<string, mixed>  $extra */
    private function newSeries(int $year = 2027, array $extra = [])
    {
        return $this->actingAs($this->team)->post('/admin/teaching/program', $extra + [
            'year' => (string) $year, 'schedule_note' => LectureSeries::DEFAULT_NOTE, 'timezone' => 'Europe/Oslo',
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function addLecture(LectureSeries $series, int $number, string $date, string $time = '16:00', array $extra = [])
    {
        return $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/lectures', $extra + [
            'number' => (string) $number, 'date' => $date, 'time' => $time, 'minutes' => '45', 'topic' => 'An invented topic '.$number,
        ]);
    }

    /** @return array<string, mixed> */
    private function lectureBody(string $date = '2027-09-08', int $number = 1, array $extra = []): array
    {
        return $extra + ['number' => (string) $number, 'date' => $date, 'time' => '16:00', 'minutes' => '45', 'topic' => 'An invented topic'];
    }

    /** Saves the settings of a series as its form does: with the year and the zone it shows. @param  array<string, mixed>  $extra */
    private function save(LectureSeries $series, array $extra)
    {
        return $this->actingAs($this->team)->put('/admin/teaching/program/series/'.$series->id, $extra + ['year' => (string) $series->year, 'timezone' => $series->timezone]);
    }

    private function series(int $year = 2027): LectureSeries
    {
        return LectureSeries::where('year', $year)->firstOrFail();
    }

    public function test_a_series_is_created_with_the_defaults(): void
    {
        $this->actingAs($this->team)->get('/admin/teaching/program')
            ->assertOk()->assertSee('New series')->assertSee('Wednesdays, 16:00 (Oslo time), live on ERN Live')
            ->assertSee('<option value="Europe/Oslo" selected>', false);

        $this->newSeries()->assertRedirect('/admin/teaching/program?year=2027')
            ->assertSessionHas('status', 'The series is created. Nothing is public until you publish it.');

        $series = $this->series();
        $this->assertSame('draft', $series->status);
        $this->assertFalse($series->takes_proposals);
        $this->assertNull($series->published_at);
        $this->assertSame('Europe/Oslo', $series->timezone);
        $this->assertSame(LectureSeries::DEFAULT_NOTE, $series->schedule_note);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('Draft')->assertSee('No lectures yet.')->assertSee('Publish the series');
    }

    public function test_a_year_is_unique_and_in_range(): void
    {
        $this->newSeries(2027)->assertSessionHasNoErrors();
        $this->newSeries(2027)->assertSessionHasErrors(['year' => 'This year already has a series.']);
        foreach (['2025', '2100', 'abc', '', '20.5'] as $year) {
            $this->newSeries(0, ['year' => $year])->assertSessionHasErrors('year');
        }
        $this->assertSame(1, LectureSeries::count());
    }

    public function test_an_unknown_time_zone_is_refused(): void
    {
        foreach (['Mars/Base', 'europe/oslo', 'Oslo', '', ['Europe/Oslo']] as $zone) {
            $this->newSeries(2027, ['timezone' => $zone])->assertSessionHasErrors(['timezone']);
        }
        $this->assertSame('Choose a time zone from the list.', session('errors')->first('timezone'));
        $this->assertSame(0, LectureSeries::count());
        $this->newSeries(2027, ['timezone' => 'America/New_York'])->assertSessionHasNoErrors();
        $this->assertSame('America/New_York', $this->series()->timezone);
    }

    public function test_call_dates_and_across_questions_are_saved(): void
    {
        $this->newSeries(2027, [
            'call_closes_on' => '2027-02-28', 'selection_period' => 'March 2027, all proposals together', 'answer_by' => '2027-04-15',
            'dates_agreed_by' => 'the end of April 2027', 'across_questions' => "First question?\r\n\r\n  Second question?  \n",
        ])->assertSessionHasNoErrors();

        $series = $this->series();
        $this->assertSame('2027-02-28', $series->call_closes_on->format('Y-m-d'));
        $this->assertSame('2027-04-15', $series->answer_by->format('Y-m-d'));
        $this->assertSame('March 2027, all proposals together', $series->selection_period);
        $this->assertSame('the end of April 2027', $series->dates_agreed_by);
        $this->assertSame("First question?\nSecond question?", $series->across_questions);

        $this->save($series, [
            'schedule_note' => 'Thursdays', 'call_closes_on' => '2027-03-01', 'answer_by' => '2027-02-01',
        ])->assertSessionHasErrors('answer_by');
        $this->save($series, ['schedule_note' => 'Thursdays', 'call_closes_on' => 'soon'])
            ->assertSessionHasErrors('call_closes_on');
        $this->save($series, ['schedule_note' => 'Thursdays'])
            ->assertRedirect('/admin/teaching/program?year=2027')->assertSessionHas('status', 'The series is saved.');
        $this->assertNull($series->fresh()->call_closes_on);
        $this->assertNull($series->fresh()->across_questions);
        $this->assertSame('Thursdays', $series->fresh()->schedule_note);
    }

    public function test_more_than_ten_across_questions_are_refused(): void
    {
        $this->newSeries(2027, ['across_questions' => implode("\n", array_fill(0, 10, 'A question?'))])->assertSessionHasNoErrors();
        $this->newSeries(2028, ['across_questions' => implode("\n", array_fill(0, 11, 'A question?'))])
            ->assertSessionHasErrors(['across_questions' => 'At most 10 lines of 300 characters each.']);
        $this->newSeries(2028, ['across_questions' => str_repeat('x', 301)])->assertSessionHasErrors('across_questions');
        $this->newSeries(2028, ['schedule_note' => str_repeat('x', 121)])->assertSessionHasErrors('schedule_note');
        $this->assertSame(1, LectureSeries::count());
    }

    public function test_year_and_zone_are_fixed_once_lectures_exist_or_published(): void
    {
        $this->newSeries(2027);
        $series = $this->series();
        $url = '/admin/teaching/program/series/'.$series->id;

        // A draft without lectures may change both.
        $this->actingAs($this->team)->put($url, ['year' => '2028', 'schedule_note' => 'x', 'timezone' => 'America/New_York'])->assertSessionHasNoErrors();
        $this->assertSame([2028, 'America/New_York'], [$series->fresh()->year, $series->fresh()->timezone]);
        $this->actingAs($this->team)->put($url, ['year' => '2027', 'schedule_note' => 'x', 'timezone' => 'Europe/Oslo'])->assertSessionHasNoErrors();

        // With a lecture, a change is refused. The same values, or none, are fine.
        $this->addLecture($series, 1, '2027-09-08');
        $this->actingAs($this->team)->put($url, ['year' => '2028', 'schedule_note' => 'x'])
            ->assertSessionHasErrors(['year' => 'The year and the time zone can change only in a draft series without lectures.']);
        $this->actingAs($this->team)->put($url, ['timezone' => 'America/New_York', 'schedule_note' => 'x'])->assertSessionHasErrors('timezone');
        $this->actingAs($this->team)->put($url, ['year' => '2027', 'timezone' => 'Europe/Oslo', 'schedule_note' => 'y'])->assertSessionHasNoErrors();
        $this->actingAs($this->team)->put($url, ['schedule_note' => 'z'])->assertSessionHasNoErrors();
        $this->assertSame([2027, 'Europe/Oslo', 'z'], [$series->fresh()->year, $series->fresh()->timezone, $series->fresh()->schedule_note]);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('can change only in a draft series without lectures');

        // Published without lectures stays fixed too.
        $published = LectureSeries::factory()->published()->create(['year' => 2033]);
        $this->actingAs($this->team)->put('/admin/teaching/program/series/'.$published->id, ['year' => '2034', 'schedule_note' => 'x'])->assertSessionHasErrors('year');
        $this->assertSame(2033, $published->fresh()->year);
    }

    public function test_lectures_are_added_and_edited(): void
    {
        $this->newSeries(2027);
        $series = $this->series();

        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('Add a lecture')->assertSee('value="16:00"', false);
        $this->addLecture($series, 1, '2027-09-08', '16:00', ['topic_description' => 'A one-line description.', 'questions' => "One?\n\nTwo?", 'minutes' => '60'])
            ->assertRedirect('/admin/teaching/program?year=2027')->assertSessionHas('status', 'The lecture is added.');

        $lecture = SeriesLecture::firstOrFail();
        $this->assertSame([1, 60, 'A one-line description.', "One?\nTwo?", null], [$lecture->number, $lecture->minutes, $lecture->topic_description, $lecture->questions, $lecture->teaching_unit_id]);
        $this->assertNull($lecture->public_speaker);
        $this->assertNull($lecture->public_title);

        $this->actingAs($this->team)->get('/admin/teaching/program/lectures/'.$lecture->id)
            ->assertOk()->assertSee('value="2027-09-08"', false)->assertSee('value="16:00"', false)->assertSee('A one-line description.');
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-09-15', 1, ['topic' => 'A new topic', 'minutes' => '90']))
            ->assertRedirect('/admin/teaching/program?year=2027')->assertSessionHas('status', 'The lecture is saved.');
        $lecture->refresh();
        $this->assertSame(['A new topic', 90, '2027-09-15 14:00:00', null, null], [$lecture->topic, $lecture->minutes, $lecture->starts_at->format('Y-m-d H:i:s'), $lecture->topic_description, $lecture->questions]);

        // Bad input.
        foreach ([['topic' => ''], ['minutes' => '14'], ['minutes' => '181'], ['minutes' => 'x'], ['topic' => str_repeat('x', 201)],
            ['topic_description' => "Two\nlines"], ['topic_description' => str_repeat('x', 501)], ['questions' => implode("\n", array_fill(0, 6, 'Q?'))],
            ['number' => '0'], ['number' => '21'], ['number' => 'a'], ['time' => '25:00'], ['time' => '4pm'], ['date' => '2027-02-31'], ['date' => 'soon']] as $bad) {
            $this->addLecture($series, 2, '2027-09-22', '16:00', $bad)->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(1, SeriesLecture::count());
        $this->addLecture($series, 2, '2027-09-22', '16:00', ['questions' => implode("\n", array_fill(0, 5, 'Q?'))])->assertSessionHasNoErrors();
    }

    public function test_a_number_is_unique_in_its_series_but_not_across_series(): void
    {
        $this->newSeries(2027);
        $this->newSeries(2028);
        $this->addLecture($this->series(2027), 1, '2027-09-08')->assertSessionHasNoErrors();
        $this->addLecture($this->series(2027), 1, '2027-09-15')->assertSessionHasErrors(['number' => 'This number is taken in this series.']);
        $this->addLecture($this->series(2028), 1, '2028-09-06')->assertSessionHasNoErrors();
        $this->addLecture($this->series(2027), 2, '2027-09-15')->assertSessionHasNoErrors();
        $second = SeriesLecture::where('number', 2)->firstOrFail();
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$second->id, $this->lectureBody('2027-09-15', 1))
            ->assertSessionHasErrors(['number' => 'This number is taken in this series.']);
        $this->assertSame(3, SeriesLecture::count());
    }

    public function test_times_are_stored_in_utc_across_the_clock_change(): void
    {
        $this->newSeries(2027);
        $this->addLecture($this->series(), 1, '2027-09-08', '16:00');
        $this->addLecture($this->series(), 2, '2027-11-03', '16:00');

        $this->assertSame(['2027-09-08 14:00:00', '2027-11-03 15:00:00'], DB::table('series_lectures')->orderBy('number')->pluck('starts_at')->all());
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')
            ->assertSee('Wednesday 8 September 2027, 16:00 (Oslo time)')->assertSee('Wednesday 3 November 2027, 16:00 (Oslo time)');
        $this->actingAs($this->team)->get('/admin/teaching/program/lectures/'.SeriesLecture::where('number', 2)->value('id'))->assertSee('value="16:00"', false);
    }

    public function test_a_series_in_another_zone_is_shown_in_that_zone(): void
    {
        $this->newSeries(2027, ['timezone' => 'America/New_York']);
        $this->addLecture($this->series(), 1, '2027-09-08', '16:00')->assertSessionHasNoErrors();

        $this->assertSame('2027-09-08 20:00:00', DB::table('series_lectures')->value('starts_at'));
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('Wednesday 8 September 2027, 16:00 (New York time)');
    }

    public function test_a_time_that_does_not_exist_is_refused(): void
    {
        $this->newSeries(2027);
        // 28 March 2027: the clocks in Oslo jump from 02:00 to 03:00.
        $this->addLecture($this->series(), 1, '2027-03-28', '02:30')
            ->assertSessionHasErrors(['time' => 'This time does not exist in Oslo time: the clocks change that night.']);
        $this->assertSame(0, SeriesLecture::count());
        $this->addLecture($this->series(), 1, '2027-03-28', '03:30')->assertSessionHasNoErrors();
        $this->assertSame('2027-03-28 01:30:00', DB::table('series_lectures')->value('starts_at'));
    }

    public function test_a_date_outside_the_series_year_is_refused(): void
    {
        $this->newSeries(2027);
        foreach (['2026-12-31', '2028-01-05'] as $date) {
            $this->addLecture($this->series(), 1, $date)->assertSessionHasErrors(['date' => 'Choose a date in 2027.']);
        }
        $this->assertSame(0, SeriesLecture::count());
    }

    public function test_the_proposals_box_stays_ticked_after_a_refused_lecture_add(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027, 'takes_proposals' => true]);

        $this->actingAs($this->team)->from('/admin/teaching/program?year=2027')
            ->post('/admin/teaching/program/series/'.$series->id.'/lectures', $this->lectureBody('2027-09-08', 1, ['topic' => '']))
            ->assertSessionHasErrors('topic');
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')
            ->assertSee('id="f-takes_proposals"', false)
            ->assertSeeInOrder(['name="takes_proposals" value="1" checked', 'Takes proposals'], false);
    }

    public function test_the_date_and_the_time_are_also_checked_when_a_lecture_is_saved(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027, 'timezone' => 'Europe/Oslo']);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2027-09-08 14:00:00']);

        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2028-01-05'))
            ->assertSessionHasErrors(['date' => 'Choose a date in 2027.']);
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-03-28', 1, ['time' => '02:30']))
            ->assertSessionHasErrors(['time' => 'This time does not exist in Oslo time: the clocks change that night.']);
        $this->assertSame('2027-09-08 14:00:00', DB::table('series_lectures')->value('starts_at'));
    }

    public function test_a_lecture_can_be_removed_from_a_published_series(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1]);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id)
            ->assertRedirect('/admin/teaching/program?year=2027')->assertSessionHas('status', 'The lecture is removed.');
        $this->assertSame(0, SeriesLecture::count());
        $this->assertTrue($series->fresh()->isPublished());
    }

    public function test_an_error_under_series_shows_on_the_page_after_the_redirect(): void
    {
        $this->newSeries(2027);
        $this->actingAs($this->team)->followingRedirects()->from('/admin/teaching/program?year=2027')
            ->post('/admin/teaching/program/series/'.$this->series()->id.'/publish')
            ->assertSee('Add a lecture first.');
    }

    public function test_a_series_changed_during_the_request_refuses_the_lecture(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027, 'timezone' => 'Europe/Oslo']);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2027-09-08 14:00:00']);

        // The first load of the series sees the old row. Then another person changes the zone.
        $change = function () use ($series): void {
            $done = false;
            LectureSeries::retrieved(function () use (&$done, $series): void {
                if (! $done) {
                    $done = true;
                    DB::table('lecture_series')->where('id', $series->id)->update(['timezone' => 'America/New_York']);
                }
            });
        };

        $change();
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/lectures', $this->lectureBody('2027-09-15', 2))
            ->assertSessionHasErrors(['series' => 'The series changed in the meantime. Reload the page.']);
        $this->assertSame(1, SeriesLecture::count());

        DB::table('lecture_series')->where('id', $series->id)->update(['timezone' => 'Europe/Oslo']);
        LectureSeries::flushEventListeners();
        $change();
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-09-15', 1, ['topic' => 'Changed']))
            ->assertSessionHasErrors(['series' => 'The series changed in the meantime. Reload the page.']);
        $this->assertSame('2027-09-08 14:00:00', DB::table('series_lectures')->value('starts_at'));
    }

    public function test_a_lecture_without_a_proposal_can_be_removed(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1]);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id)
            ->assertRedirect('/admin/teaching/program?year=2027')->assertSessionHas('status', 'The lecture is removed.');
        $this->assertSame(0, SeriesLecture::count());
    }

    public function test_a_lecture_with_a_public_speaker_cannot_be_removed(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027]);
        $lecture = SeriesLecture::factory()->withPublicSpeaker()->create(['lecture_series_id' => $series->id, 'number' => 1]);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id)
            ->assertSessionHasErrors(['series' => 'This lecture has a public speaker. It cannot be removed.']);
        $this->assertSame(1, SeriesLecture::count());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_number_is_fixed_in_a_published_series(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2027-09-08 14:00:00']);

        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-09-08', 2))
            ->assertSessionHasErrors(['number' => "The number cannot change in a published series: the lecture's address is permanent."]);
        $this->assertSame(1, $lecture->fresh()->number);
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-09-08', 1, ['topic' => 'Changed']))->assertSessionHasNoErrors();
        $this->assertSame('Changed', $lecture->fresh()->topic);
        // A new lecture can still be added to a published series.
        $this->addLecture($series, 2, '2027-09-22')->assertSessionHasNoErrors();
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('This series is public. Changes to dates and topics show on the site at once.');
    }

    public function test_a_unit_is_linked_and_its_deletion_clears_the_link(): void
    {
        $unit = TeachingUnit::factory()->create(['title' => 'An invented unit for the series']);
        $this->newSeries(2027);

        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('No teaching unit yet')->assertSee('An invented unit for the series');
        $this->addLecture($this->series(), 1, '2027-09-08', '16:00', ['teaching_unit_id' => (string) $unit->id])->assertSessionHasNoErrors();
        $lecture = SeriesLecture::firstOrFail();
        $this->assertSame($unit->id, $lecture->teaching_unit_id);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('An invented unit for the series');

        $unit->delete();
        $this->assertNull($lecture->fresh()->teaching_unit_id);
        $this->assertSame(1, SeriesLecture::count());
    }

    public function test_an_unknown_unit_is_refused(): void
    {
        $this->newSeries(2027);
        foreach (['99999', 'abc', ['1']] as $bad) {
            $this->addLecture($this->series(), 1, '2027-09-08', '16:00', ['teaching_unit_id' => $bad])
                ->assertSessionHasErrors(['teaching_unit_id' => 'Choose a teaching unit from the list.']);
        }
        $this->assertSame(0, SeriesLecture::count());
    }

    public function test_publishing_needs_a_lecture(): void
    {
        $this->newSeries(2027);
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$this->series()->id.'/publish')
            ->assertSessionHasErrors(['series' => 'Add a lecture first.']);
        $this->assertSame('draft', $this->series()->status);
        $this->assertSame(1, TeachingLog::count());
    }

    public function test_publish_and_back_to_draft(): void
    {
        $this->newSeries(2027);
        $series = $this->series();
        $this->addLecture($series, 1, '2027-09-08');

        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/publish')
            ->assertRedirect('/admin/teaching/program?year=2027')
            ->assertSessionHas('status', 'The series is published. Its dates and topics are public. Speakers stay hidden until the program is published.');
        $this->assertSame('published', $series->fresh()->status);
        $this->assertNotNull($series->fresh()->published_at);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2027')->assertSee('Published on')->assertSee('Back to draft');
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/publish')->assertSessionHasErrors('series');

        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/draft')->assertSessionHas('status', 'The series is back to draft.');
        $this->assertSame('draft', $series->fresh()->status);
        $this->assertNull($series->fresh()->published_at);
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/draft')->assertSessionHasErrors('series');
    }

    public function test_back_to_draft_is_refused_with_a_public_speaker(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1]);
        SeriesLecture::factory()->withPublicSpeaker()->create(['lecture_series_id' => $series->id, 'number' => 2]);

        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/draft')
            ->assertSessionHasErrors(['series' => 'A lecture of this series has a public speaker, so the series stays published.']);
        $this->assertSame('published', $series->fresh()->status);
        $this->assertNotNull($series->fresh()->published_at);
    }

    public function test_only_one_series_takes_proposals(): void
    {
        $this->newSeries(2027, ['takes_proposals' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($this->series(2027)->takes_proposals);

        $this->newSeries(2028, ['takes_proposals' => '1'])
            ->assertSessionHasErrors(['takes_proposals' => 'Another series takes proposals: 2027. Switch it off there first.']);
        $this->assertSame(1, LectureSeries::count());

        $this->newSeries(2028)->assertSessionHasNoErrors();
        $this->save($this->series(2028), ['schedule_note' => 'x', 'takes_proposals' => '1'])->assertSessionHasErrors('takes_proposals');
        $this->assertFalse($this->series(2028)->takes_proposals);

        // Saving the series that has it keeps it. Switching it off frees the other.
        $this->save($this->series(2027), ['schedule_note' => 'x', 'takes_proposals' => '1'])->assertSessionHasNoErrors();
        $this->save($this->series(2027), ['schedule_note' => 'x'])->assertSessionHasNoErrors();
        $this->assertFalse($this->series(2027)->takes_proposals);
        $this->save($this->series(2028), ['schedule_note' => 'x', 'takes_proposals' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([false, true], [$this->series(2027)->takes_proposals, $this->series(2028)->takes_proposals]);
        $this->assertSame(1, LectureSeries::where('takes_proposals', true)->count());
    }

    public function test_each_change_logs_series_changed_with_the_actor_and_no_topic(): void
    {
        $this->newSeries(2027);
        $series = $this->series();
        $this->save($series, ['schedule_note' => 'A secret note']);
        $this->addLecture($series, 1, '2027-09-08', '16:00', ['topic' => 'A secret topic']);
        $lecture = SeriesLecture::firstOrFail();
        $this->actingAs($this->team)->put('/admin/teaching/program/lectures/'.$lecture->id, $this->lectureBody('2027-09-08', 1, ['topic' => 'A secret topic']));
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/publish');
        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/draft');
        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id);

        $this->assertSame(
            ['2027 created', '2027 saved', '2027 lecture 1 added', '2027 lecture 1 saved', '2027 published', '2027 back to draft', '2027 lecture 1 removed'],
            TeachingLog::orderBy('id')->pluck('detail')->all(),
        );
        $this->assertSame(['series_changed'], TeachingLog::distinct()->pluck('action')->all());
        $this->assertSame([$this->team->id], TeachingLog::distinct()->pluck('actor_id')->all());
        $this->assertStringNotContainsString('secret', json_encode(TeachingLog::all()->toArray()));
    }

    public function test_a_refused_form_writes_no_log_line(): void
    {
        $this->newSeries(2027, ['timezone' => 'Nowhere/Land']);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_texts_are_escaped(): void
    {
        $evil = '<script>alert(1)</script>';
        $unit = TeachingUnit::factory()->create(['title' => 'Unit '.$evil]);
        $series = LectureSeries::factory()->create(['year' => 2027, 'schedule_note' => 'Note '.$evil, 'selection_period' => 'Sel '.$evil, 'across_questions' => 'Q '.$evil]);
        $lecture = SeriesLecture::factory()->create([
            'lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2027-09-08 14:00:00',
            'topic' => 'Topic '.$evil, 'topic_description' => 'Desc '.$evil, 'questions' => 'Ask '.$evil, 'teaching_unit_id' => $unit->id,
        ]);

        foreach (['/admin/teaching/program?year=2027', '/admin/teaching/program/lectures/'.$lecture->id] as $address) {
            $this->actingAs($this->team)->get($address)->assertOk()->assertDontSee($evil, false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        }
    }

    public function test_choosing_a_series_by_year(): void
    {
        LectureSeries::factory()->create(['year' => 2030, 'schedule_note' => 'Note of the year 2030']);
        LectureSeries::factory()->create(['year' => 2031, 'schedule_note' => 'Note of the year 2031']);

        $this->actingAs($this->team)->get('/admin/teaching/program')->assertSee('Note of the year 2031')->assertDontSee('Note of the year 2030')
            ->assertSee('>Show</button>', false);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2030')->assertSee('Note of the year 2030')->assertDontSee('Note of the year 2031');
        foreach (['1999', 'abc', '', '2030abc'] as $year) {
            $this->actingAs($this->team)->get('/admin/teaching/program?year='.$year)->assertOk()->assertSee('Note of the year 2031');
        }
        $this->actingAs($this->team)->get('/admin/teaching/program?year[]=2030')->assertOk()->assertSee('Note of the year 2031');
        $this->actingAs($this->team)->get('/admin/teaching/program?new=1')->assertOk()->assertSee('Create the series')->assertDontSee('Note of the year 2031');
    }
}
