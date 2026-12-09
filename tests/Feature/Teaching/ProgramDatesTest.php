<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Teaching\ProgramDates;
use App\Teaching\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-21: the date of a proposal in the draft program. Nothing here is public. All people are invented. */
class ProgramDatesTest extends TestCase
{
    use MakesMyLectures;
    use MakesProgram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTeam();
    }

    private function draftOf(LectureProposal $proposal): ?SeriesLecture
    {
        return SeriesLecture::query()->where('proposal_id', $proposal->id)->first();
    }

    public function test_moving_to_scheduled_takes_the_first_free_date_of_its_series(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1);
        $proposal = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => $series->id]);

        $this->move($proposal, 'next')->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHas('status', 'Moved to: Scheduled. It is in the draft program now, not public yet.');

        $this->assertSame($this->lectureOf($series, 2)->id, $this->draftOf($proposal)->id);
        $this->assertNull($this->lectureOf($series, 2)->public_proposal_id);
        $this->assertSame('2031 lecture 2', TeachingLog::where('action', 'date')->sole()->detail);
    }

    public function test_the_first_free_date_is_the_earliest_even_when_it_was_added_last(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2031]);
        // The later date gets the lower id: the order of the ids must not decide.
        $later = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2, 'starts_at' => '2031-10-01 14:00:00', 'topic' => 'Invented later topic']);
        $earlier = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00', 'topic' => 'Invented earlier topic']);
        $this->assertLessThan($earlier->id, $later->id);
        $proposal = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => $series->id]);

        $this->move($proposal, 'next')->assertSessionHasNoErrors();

        $this->assertSame($earlier->id, $this->draftOf($proposal)->id);
    }

    public function test_the_first_free_date_skips_lectures_that_have_started(): void
    {
        $series = $this->seriesWithLectures();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['starts_at' => '2020-09-09 14:00:00']);
        $proposal = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => $series->id]);

        $this->move($proposal, 'next');

        $this->assertSame($this->lectureOf($series, 2)->id, $this->draftOf($proposal)->id);
    }

    public function test_moving_to_scheduled_without_a_free_date_leaves_no_date(): void
    {
        $series = $this->seriesWithLectures(2031, 1);
        $this->scheduled($series, 1);
        $proposal = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => $series->id]);
        $withoutSeries = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => null]);

        $this->move($proposal, 'next')->assertSessionHas('status', 'Moved to: Scheduled. No date is free in its series. Choose one below.');
        $this->move($withoutSeries, 'next')->assertSessionHas('status', 'Moved to: Scheduled. No date is free in its series. Choose one below.');

        $this->assertNull($this->draftOf($proposal));
        $this->assertNull($this->draftOf($withoutSeries));
        $this->assertSame(3, (int) $proposal->fresh()->step);
        $this->assertSame(0, TeachingLog::where('action', 'date')->count());
    }

    public function test_a_hand_added_scheduled_proposal_gets_its_date_here(): void
    {
        $series = $this->seriesWithLectures(2031, 2);
        $proposal = LectureProposal::factory()->create(['step' => 3, 'source' => LectureProposal::SOURCE_MANUAL, 'lecture_series_id' => null]);
        $page = $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertOk();
        $page->assertSee('<option value="" selected>No date</option>', false)->assertSee('Autumn series 2031')->assertSee('Save the date')
            ->assertSee('A proposal enters the draft program when it has a date. Nothing is public until the program is published.');

        $this->setDate($proposal, $this->lectureOf($series, 2)->id)->assertRedirect()->assertSessionHas('status', 'Date changed in the draft program.');

        $this->assertSame($this->lectureOf($series, 2)->id, $this->draftOf($proposal)->id);
        $this->assertNull($this->lectureOf($series, 2)->public_title);
    }

    public function test_a_date_is_chosen_from_another_series(): void
    {
        $old = $this->seriesWithLectures(2031, 1);
        $next = $this->seriesWithLectures(2032, 2);
        $proposal = $this->scheduled($old, null, ['step' => 3]);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertSee('Autumn series 2031')->assertSee('Autumn series 2032');

        $this->setDate($proposal, $this->lectureOf($next, 2)->id)->assertSessionHas('status', ProgramDates::CHANGED);

        $this->assertSame($this->lectureOf($next, 2)->id, $this->draftOf($proposal)->id);
    }

    public function test_changing_the_date_frees_the_old_one_and_logs_it(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);

        $this->setDate($proposal, $this->lectureOf($series, 3)->id)->assertSessionHas('status', ProgramDates::CHANGED);

        $this->assertNull($this->lectureOf($series, 1)->proposal_id);
        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 3)->proposal_id);
        $this->assertSame('2031 lecture 3', TeachingLog::where('action', 'date')->sole()->detail);
        $this->assertSame($this->team->id, (int) TeachingLog::where('action', 'date')->sole()->actor_id);
    }

    public function test_choosing_the_same_date_changes_nothing(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);

        $this->setDate($proposal, $this->lectureOf($series, 1)->id)->assertSessionHas('status', ProgramDates::SAME);

        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_taken_date_is_refused_with_the_mockup_message(): void
    {
        $series = $this->seriesWithLectures();
        $other = $this->scheduled($series, 1);
        $proposal = $this->scheduled($series, 2);

        $this->setDate($proposal, $this->lectureOf($series, 1)->id)->assertSessionHasErrors(['lecture_id' => 'This date is taken by another lecture.']);

        $this->assertSame($other->id, (int) $this->lectureOf($series, 1)->proposal_id);
        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 2)->proposal_id);
    }

    public function test_a_past_lecture_cannot_be_chosen(): void
    {
        $series = $this->seriesWithLectures();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 3)->id)->update(['starts_at' => '2020-09-09 14:00:00']);
        $proposal = $this->scheduled($series, 1);

        $this->setDate($proposal, $this->lectureOf($series, 3)->id)->assertSessionHasErrors(['lecture_id' => 'Choose a date that lies ahead.']);

        $this->assertSame($this->lectureOf($series, 1)->id, $this->draftOf($proposal)->id);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertDontSee('<option value="'.$this->lectureOf($series, 3)->id.'"', false);
    }

    public function test_the_date_of_a_started_lecture_cannot_change(): void
    {
        $series = $this->seriesWithLectures();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['starts_at' => '2020-09-09 14:00:00']);
        $proposal = $this->scheduled($series, 1);

        $this->setDate($proposal, null)->assertSessionHasErrors(['lecture_id' => 'The lecture has taken place. Its date cannot change.']);
        $this->setDate($proposal, $this->lectureOf($series, 2)->id)->assertSessionHasErrors(['lecture_id' => ProgramDates::STARTED]);

        $this->assertSame($this->lectureOf($series, 1)->id, $this->draftOf($proposal)->id);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertSee('The lecture has taken place.')->assertDontSee('name="lecture_id"', false);
    }

    public function test_no_date_frees_the_lecture_without_moving_the_step(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['step' => 4]);

        $this->setDate($proposal, null)->assertSessionHas('status', 'The date is cleared in the draft program.');

        $this->assertNull($this->draftOf($proposal));
        $this->assertSame(4, (int) $proposal->fresh()->step);
        $this->assertSame('cleared', TeachingLog::where('action', 'date')->sole()->detail);
    }

    public function test_clearing_the_date_restarts_the_retention_clock(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['step' => 4, 'step_changed_at' => now()->subMonths(13)]);

        $this->setDate($proposal, null)->assertSessionHas('status', ProgramDates::CLEARED);
        $this->artisan('ern:delete-old-proposals')->assertSuccessful();

        $this->assertNotNull(LectureProposal::find($proposal->id));
        $this->assertTrue($proposal->fresh()->step_changed_at->greaterThan(now()->subMinute()));
    }

    public function test_changing_the_date_restarts_the_retention_clock_and_choosing_the_same_date_does_not(): void
    {
        $series = $this->seriesWithLectures();
        $old = now()->subMonths(13)->startOfSecond();
        $proposal = $this->scheduled($series, 1, ['step' => 4, 'step_changed_at' => $old]);

        $this->setDate($proposal, $this->lectureOf($series, 1)->id)->assertSessionHas('status', ProgramDates::SAME);
        $this->assertSame($old->format('Y-m-d H:i:s'), $proposal->fresh()->step_changed_at->format('Y-m-d H:i:s'));

        $this->setDate($proposal, $this->lectureOf($series, 2)->id)->assertSessionHas('status', ProgramDates::CHANGED);
        $this->assertTrue($proposal->fresh()->step_changed_at->greaterThan(now()->subMinute()));
    }

    public function test_the_date_is_freed_on_step_back_from_scheduled(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);

        $this->move($proposal, 'back')->assertSessionHas('status', 'Moved back to: Selected. The date is free again. The public program changes when you publish it.');

        $this->assertNull($this->draftOf($proposal));
        $this->assertSame(['cleared'], TeachingLog::where('action', 'date')->pluck('detail')->all());
    }

    public function test_the_date_is_kept_on_step_back_from_materials(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['step' => 4]);

        $this->move($proposal, 'back')->assertSessionHas('status', 'Moved back to: Scheduled.');

        $this->assertSame($this->lectureOf($series, 1)->id, $this->draftOf($proposal)->id);
    }

    /** @return array<string, array{string}> */
    public static function outcomes(): array
    {
        return ['deferred' => ['deferred'], 'withdrawn' => ['withdrawn'], 'canceled' => ['canceled']];
    }

    #[DataProvider('outcomes')]
    public function test_the_date_is_freed_on_every_outcome_and_reopen_does_not_restore_it(string $outcome): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);

        $this->move($proposal, 'outcome', ['outcome' => $outcome])->assertSessionHasNoErrors();

        $this->assertNull($this->draftOf($proposal));
        $this->move($proposal, 'reopen')->assertSessionHasNoErrors();
        $this->assertNull($proposal->fresh()->outcome);
        $this->assertNull($this->draftOf($proposal));
        $this->assertNull($this->lectureOf($series, 1)->proposal_id);
    }

    public function test_a_date_below_scheduled_or_with_an_outcome_is_refused(): void
    {
        $series = $this->seriesWithLectures();
        $early = LectureProposal::factory()->create(['step' => 2, 'lecture_series_id' => $series->id]);
        $closed = LectureProposal::factory()->create(['step' => 3, 'lecture_series_id' => $series->id, 'outcome' => 'deferred', 'outcome_at' => now()]);

        $this->setDate($early, $this->lectureOf($series, 1)->id)->assertSessionHasErrors(['lecture_id' => 'Choose a date once the proposal is scheduled.']);
        $this->setDate($closed, $this->lectureOf($series, 1)->id)->assertSessionHasErrors(['lecture_id' => ProgramDates::TOO_EARLY]);

        $this->assertSame(0, SeriesLecture::whereNotNull('proposal_id')->count());
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$early->id)->assertDontSee('name="lecture_id"', false);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$closed->id)->assertDontSee('name="lecture_id"', false);
    }

    public function test_a_stale_lecture_or_step_is_refused(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);

        $this->setDate($proposal, $this->lectureOf($series, 2)->id, ['at_lecture' => (string) $this->lectureOf($series, 3)->id])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->setDate($proposal, $this->lectureOf($series, 2)->id, ['at_lecture' => ''])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->setDate($proposal, $this->lectureOf($series, 2)->id, ['at_step' => '4'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->setDate($proposal, $this->lectureOf($series, 2)->id, ['at_outcome' => 'declined'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);

        $this->assertSame($this->lectureOf($series, 1)->id, $this->draftOf($proposal)->id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_forged_list_gives_a_validation_error(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);
        $own = $this->lectureOf($series, 1)->id;

        foreach ([['1', '2'], 'abc', '0', '-3', '999999'] as $bad) {
            $this->setDate($proposal, $own, ['lecture_id' => $bad])->assertSessionHasErrors(['lecture_id' => ProgramDates::BAD]);
        }
        $this->setDate($proposal, $own, ['at_lecture' => ['1']])->assertSessionHasErrors(['at_lecture' => ProposalWorkflow::STALE]);
        $this->setDate($proposal, $own, ['at_step' => ['3']])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);

        $this->assertSame($own, $this->draftOf($proposal)->id);
    }

    public function test_the_select_marks_taken_dates_and_shows_the_own_one(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1);
        $proposal = $this->scheduled($series, 2);

        $page = $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertOk();

        $page->assertSee('(taken)')->assertSee('Lecture 1 (taken)')->assertDontSee('Lecture 2 (taken)')
            ->assertSee('<option value="'.$this->lectureOf($series, 2)->id.'" selected>', false)
            ->assertSee('No date</option>', false)->assertSee('name="at_lecture" value="'.$this->lectureOf($series, 2)->id.'"', false);
    }

    public function test_date_log_lines_hold_no_title_or_name(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['title' => 'Secret invented title', 'name' => 'Zora Hiddenname']);
        $this->setDate($proposal, $this->lectureOf($series, 2)->id);
        $this->setDate($proposal, null);

        $dump = json_encode(TeachingLog::all()->toArray());
        $this->assertStringNotContainsString('Secret', $dump);
        $this->assertStringNotContainsString('Hiddenname', $dump);
        $this->assertSame(['2031 lecture 2', 'cleared'], TeachingLog::where('action', 'date')->orderBy('id')->pluck('detail')->all());
    }

    public function test_a_lecture_with_a_scheduled_proposal_cannot_be_removed(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1);
        $lecture = $this->lectureOf($series, 1);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id)->assertSessionHasErrors(['series' => 'Unschedule the proposal first.']);

        $this->assertNotNull(SeriesLecture::find($lecture->id));
    }

    public function test_a_lecture_without_a_proposal_can_still_be_removed(): void
    {
        $series = $this->seriesWithLectures();
        $lecture = $this->lectureOf($series, 1);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$lecture->id)->assertSessionHas('status', 'The lecture is removed.');

        $this->assertNull(SeriesLecture::find($lecture->id));
    }

    public function test_unscheduling_first_lets_the_lecture_be_removed(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);
        $this->setDate($proposal, null);

        $this->actingAs($this->team)->delete('/admin/teaching/program/lectures/'.$this->lectureOf($series, 1)->id)->assertSessionHas('status', 'The lecture is removed.');
    }

    public function test_a_deleted_proposal_frees_its_date(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['step' => 3]);
        $this->assertNotNull($this->draftOf($proposal));

        $proposal->delete();

        $this->assertNull($this->lectureOf($series, 1)->proposal_id);
    }
}
