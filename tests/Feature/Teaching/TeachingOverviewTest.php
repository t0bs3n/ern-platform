<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TeachingOverviewTest extends TestCase
{
    use MakesTeachingOverview;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixTime();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_withdrawn_recording_on_a_unit_shows_a_line_with_a_link_to_the_unit(): void
    {
        $unit = $this->unit(['permission_recording' => false, 'permission_withdrawn_at' => now()->subDays(2)]);

        $this->overview($this->team)->assertOk()
            ->assertSee('A speaker withdrew permission for a recording')
            ->assertSee('Open the unit')
            ->assertSee(route('admin.teaching.units.edit', $unit->id), false)
            ->assertSee('Owner: Lecture team');
    }

    public function test_a_withdrawn_recording_on_a_proposal_without_a_unit_shows_a_line_to_the_proposal(): void
    {
        $proposal = $this->proposal(['step' => 3, 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDays(3)]);

        $this->overview($this->team)->assertOk()
            ->assertSee('A speaker withdrew permission for a recording')
            ->assertSee('Open the proposal')
            ->assertSee(route('admin.teaching.proposals.show', $proposal->id), false);
    }

    public function test_a_proposal_with_a_unit_gives_one_line_not_two(): void
    {
        $proposal = $this->proposal(['step' => 4, 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);
        $this->unit(['lecture_proposal_id' => $proposal->id, 'permission_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);

        $html = $this->overview($this->team)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'A speaker withdrew permission for a recording'));
    }

    public function test_a_proposal_withdrawal_shows_a_line_when_its_unit_still_has_the_recording_permission(): void
    {
        $proposal = $this->proposal(['step' => 4, 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);
        $this->unit(['lecture_proposal_id' => $proposal->id, 'permission_recording' => true]);

        $html = $this->overview($this->team)->assertOk()
            ->assertSee('Open the proposal')
            ->assertSee(route('admin.teaching.proposals.show', $proposal->id), false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'A speaker withdrew permission for a recording'));
    }

    public function test_the_withdrawal_line_edge_is_thirty_days(): void
    {
        $unit = $this->unit(['permission_recording' => false, 'permission_withdrawn_at' => now()->subDays(30)->addMinute()]);
        $this->overview($this->team)->assertSee('A speaker withdrew permission for a recording');

        $unit->forceFill(['permission_withdrawn_at' => now()->subDays(30)->subMinute()])->save();
        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');

        $proposal = $this->proposal(['step' => 3, 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDays(30)->addMinute()]);
        $this->overview($this->team)->assertSee(route('admin.teaching.proposals.show', $proposal->id), false);
        $proposal->forceFill(['permission_withdrawn_at' => now()->subDays(30)->subMinute()])->save();
        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');
    }

    public function test_a_unit_withdrawal_line_survives_deleting_its_proposal(): void
    {
        $proposal = $this->proposal(['step' => 4, 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);
        $unit = $this->unit(['lecture_proposal_id' => $proposal->id, 'permission_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);

        $proposal->delete();

        $html = $this->overview($this->team)->assertOk()
            ->assertSee('Open the unit')
            ->assertSee(route('admin.teaching.units.edit', $unit->id), false)
            ->assertDontSee(route('admin.teaching.proposals.show', $proposal->id), false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'A speaker withdrew permission for a recording'));
    }

    public function test_the_withdrawal_line_goes_after_thirty_days_and_when_the_permission_is_given_again(): void
    {
        $old = $this->unit(['permission_recording' => false, 'permission_withdrawn_at' => now()->subDays(31)]);
        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');

        $old->forceFill(['permission_withdrawn_at' => now()->subDays(29)])->save();
        $this->overview($this->team)->assertSee('A speaker withdrew permission for a recording');

        $old->forceFill(['permission_recording' => true])->save();
        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');
    }

    public function test_a_withdrawal_of_the_slides_only_shows_no_withdrawal_line(): void
    {
        $this->unit(['permission_recording' => true, 'permission_slides_share' => false, 'permission_withdrawn_at' => now()->subDay()]);
        $this->proposal(['step' => 3, 'perm_recording' => true, 'perm_slides_share' => false, 'permission_withdrawn_at' => now()->subDay()]);

        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');
    }

    public function test_a_proposal_with_an_outcome_shows_no_withdrawal_line(): void
    {
        $this->proposal(['step' => 3, 'outcome' => 'canceled', 'perm_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);

        $this->overview($this->team)->assertDontSee('A speaker withdrew permission for a recording');
    }

    public function test_waiting_proposals_show_the_count_and_the_answer_date(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027]);
        $series->forceFill(['answer_by' => '2027-04-15'])->save();
        $this->proposal(['step' => 0, 'lecture_series_id' => $series->id]);
        $this->proposal(['step' => 1, 'lecture_series_id' => $series->id]);
        $this->proposal(['step' => 1, 'lecture_series_id' => $series->id]);
        $this->proposal(['step' => 1, 'lecture_series_id' => $series->id, 'outcome' => 'declined']);
        $this->proposal(['step' => 2, 'lecture_series_id' => $series->id]);

        $this->overview($this->team)->assertOk()
            ->assertSee('3 proposals wait for an answer, due 15 April 2027')
            ->assertSee('Review');
    }

    public function test_the_answer_date_comes_from_the_series_of_the_waiting_proposals_only(): void
    {
        $waiting = LectureSeries::factory()->create(['year' => 2027]);
        $waiting->forceFill(['answer_by' => '2027-04-15'])->save();
        $this->proposal(['step' => 0, 'lecture_series_id' => $waiting->id]);

        $earlier = LectureSeries::factory()->create(['year' => 2028]);
        $earlier->forceFill(['answer_by' => '2027-03-01'])->save();
        $this->proposal(['step' => 2, 'lecture_series_id' => $earlier->id]);
        $this->proposal(['step' => 1, 'lecture_series_id' => $earlier->id, 'outcome' => 'declined']);

        $this->overview($this->team)->assertOk()
            ->assertSee('1 proposal waits for an answer, due 15 April 2027')
            ->assertDontSee('1 March 2027');
    }

    public function test_one_waiting_proposal_reads_in_the_singular(): void
    {
        $this->proposal(['step' => 0]);

        $this->overview($this->team)->assertSee('1 proposal waits for an answer');
    }

    public function test_waiting_proposals_without_an_answer_date_show_no_date(): void
    {
        $this->proposal(['step' => 0]);
        $this->proposal(['step' => 1]);

        $this->overview($this->team)->assertSee('2 proposals wait for an answer')->assertDontSee('due ');
    }

    public function test_no_waiting_proposals_show_no_line_and_the_tile_shows_zero(): void
    {
        $this->proposal(['step' => 2]);

        $this->overview($this->team)->assertOk()
            ->assertDontSee('wait for an answer')
            ->assertDontSee('waits for an answer')
            ->assertSeeInOrder(['<b>0</b><span>Proposals to answer</span>'], false);
    }

    public function test_the_tile_proposals_to_answer_shows_the_count(): void
    {
        $this->proposal(['step' => 0]);
        $this->proposal(['step' => 1]);
        $this->proposal(['step' => 3]);

        $this->overview($this->team)->assertOk()
            ->assertSee('<b>2</b><span>Proposals to answer</span>', false)
            ->assertSee(route('admin.teaching.proposals'), false);
    }

    public function test_materials_due_shows_one_line_per_lecture_within_21_days(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $this->lectureIn($series, 1, 24 * 21, $this->proposal(['step' => 3]));
        $second = $this->proposal(['step' => 4]);
        $this->lectureIn($series, 2, 24 * 10, $second);
        $this->lectureIn($series, 3, 24 * 21 + 1, $this->proposal(['step' => 3]));
        $this->lectureIn($series, 4, -1, $this->proposal(['step' => 4]));

        $html = $this->overview($this->team)->assertOk()
            ->assertSee('Materials for the lecture on 18 December 2026 are due two weeks before the lecture')
            ->assertSee('Materials for the lecture on 29 December 2026 are due two weeks before the lecture')
            ->assertDontSee('Materials for the lecture on 30 December 2026')
            ->assertSee(route('admin.teaching.proposals.show', $second->id), false)
            ->assertSee('Open the proposal')
            ->getContent();
        $this->assertSame(2, substr_count($html, 'Materials for the lecture on'));
    }

    public function test_materials_due_disappears_once_the_materials_are_sent_or_the_proposal_has_an_outcome(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $sent = $this->proposal(['step' => 4]);
        $out = $this->proposal(['step' => 4]);
        $this->lectureIn($series, 1, 48, $sent);
        $this->lectureIn($series, 2, 72, $out);
        $this->overview($this->team)->assertSee('Materials for the lecture on');

        $sent->forceFill(['materials_sent_at' => now()])->save();
        $out->forceFill(['outcome' => 'canceled'])->save();
        $this->overview($this->team)->assertDontSee('Materials for the lecture on');
    }

    public function test_materials_due_names_the_owner_or_the_lecture_team(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $owner = User::factory()->create(['first_name' => 'Amara', 'last_name' => 'Okafor']);
        $left = User::factory()->create(['first_name' => 'Leaving', 'last_name' => 'Person']);
        $left->forceFill(['membership_ended_at' => now()->subDay()])->save();
        $this->lectureIn($series, 1, 24, $this->proposal(['step' => 3, 'owner_id' => $owner->id]));
        $this->lectureIn($series, 2, 48, $this->proposal(['step' => 3]));
        $this->lectureIn($series, 3, 72, $this->proposal(['step' => 3, 'owner_id' => $left->id]));

        // The three materials lines come first, in the order of the lectures: owner, no owner, owner who left.
        $this->overview($this->team)->assertOk()
            ->assertSeeInOrder(['are due two weeks', 'Owner: Amara Okafor', 'are due two weeks', 'Owner: Lecture team', 'are due two weeks', 'Owner: Lecture team'])
            ->assertDontSee('Leaving Person');
    }

    public function test_materials_due_never_shows_the_speaker_name_or_the_title(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $this->lectureIn($series, 1, 24, $this->proposal(['step' => 3, 'name' => 'Zora Invented', 'title' => 'A secret invented title']));
        $this->proposal(['step' => 0, 'name' => 'Zora Invented', 'title' => 'A secret invented title']);
        $this->unit(['permission_recording' => false, 'permission_withdrawn_at' => now()->subDay(), 'speaker_line' => 'Zora Invented (example)']);

        $this->overview($this->team)->assertOk()
            ->assertSee('Materials for the lecture on')
            ->assertDontSee('Zora')
            ->assertDontSee('secret invented title');
    }

    public function test_sent_changes_show_a_line_until_they_are_accepted(): void
    {
        $one = $this->proposal(['step' => 4, 'mat_reading' => 'Invented', 'mat_reading_at' => now()->subHours(3), 'materials_sent_at' => now()->subHours(2)]);
        $this->overview($this->team)->assertSee('Changes from a speaker wait for review')->assertSee(route('admin.teaching.library'), false);

        $two = $this->proposal(['step' => 5, 'mat_activity' => 'Invented', 'mat_activity_at' => now()->subHours(3), 'materials_sent_at' => now()->subHours(2)]);
        $this->overview($this->team)->assertSee('Changes from 2 speakers wait for review');

        $one->forceFill(['materials_accepted_at' => now()->subHour()])->save();
        $two->forceFill(['outcome' => 'canceled'])->save();
        $this->overview($this->team)->assertDontSee('Changes from');
    }

    public function test_changes_that_were_never_sent_or_belong_to_an_early_proposal_show_no_line(): void
    {
        $this->proposal(['step' => 4, 'mat_reading' => 'Invented', 'mat_reading_at' => now()->subHours(3)]);
        $this->proposal(['step' => 2, 'mat_reading' => 'Invented', 'mat_reading_at' => now()->subHours(3), 'materials_sent_at' => now()->subHours(2)]);

        $this->overview($this->team)->assertDontSee('Changes from');
    }

    public function test_program_line_appears_when_the_draft_differs_and_goes_after_publishing(): void
    {
        $series = $this->seriesWithLectures(2031, 3, true);
        $this->scheduled($series, 1);

        $this->overview($this->team)->assertOk()
            ->assertSee('The autumn program has changes that are not public')
            ->assertSee('Preview and publish')
            ->assertSee(e(route('admin.teaching.program', ['year' => 2031, 'preview' => 1])), false);

        $this->publishProgram($series)->assertRedirect();
        $this->overview($this->team)->assertDontSee('The autumn program has changes that are not public');
    }

    public function test_program_line_ignores_a_draft_series(): void
    {
        $draft = $this->seriesWithLectures(2032, 2, false);
        $this->scheduled($draft, 1);

        $this->overview($this->team)->assertDontSee('The autumn program has changes that are not public');
    }

    public function test_program_line_ignores_a_published_series_whose_only_lecture_is_past(): void
    {
        $past = LectureSeries::factory()->published()->create(['year' => 2026]);
        $proposal = $this->proposal(['step' => 3, 'lecture_series_id' => $past->id]);
        $lecture = $this->lectureIn($past, 1, -48, $proposal);
        // The public copy is different from the draft, so only the "ahead" rule keeps the line away.
        $lecture->forceFill(['public_title' => 'An old public title', 'public_speaker' => 'Someone Else', 'public_proposal_id' => null])->save();

        $this->overview($this->team)->assertOk()->assertDontSee('The autumn program has changes that are not public');
    }

    public function test_the_program_chip_says_draft_to_publish_only_when_the_draft_differs(): void
    {
        $series = $this->seriesWithLectures(2031, 2, true);
        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertOk()
            ->assertSee('Autumn program')->assertDontSee('draft to publish');

        $this->scheduled($series, 1);
        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertOk()
            ->assertSee('Autumn program · draft to publish');
    }

    public function test_lectures_without_a_speaker_are_counted_for_the_next_series_only(): void
    {
        $next = $this->seriesWithLectures(2031, 3, true);
        $this->seriesWithLectures(2032, 4, true);
        $this->scheduled($next, 1);
        $this->scheduled($next, 2, ['outcome' => 'canceled']);

        $this->overview($this->team)->assertOk()
            ->assertSee('2 lectures of the autumn series have no speaker')
            ->assertSee('See the program')
            ->assertSee(e(route('admin.teaching.program', ['year' => 2031])), false);
    }

    public function test_one_lecture_without_a_speaker_reads_in_the_singular(): void
    {
        $series = $this->seriesWithLectures(2031, 2, true);
        $this->scheduled($series, 1);

        $this->overview($this->team)->assertSee('1 lecture of the autumn series has no speaker');
    }

    public function test_no_lectures_ahead_show_no_speaker_line(): void
    {
        $past = LectureSeries::factory()->published()->create(['year' => 2026]);
        $this->lectureIn($past, 1, -48);

        $this->overview($this->team)->assertDontSee('has no speaker')->assertDontSee('have no speaker');
    }

    public function test_units_without_permissions_are_counted_and_the_line_goes_when_a_permission_is_recorded(): void
    {
        $first = $this->unit(['permissions_at' => null]);
        $this->overview($this->team)->assertSee('One teaching unit has no signed permissions yet')->assertSee('Open the library');

        $second = $this->unit(['permissions_at' => null]);
        $this->overview($this->team)->assertSee('2 teaching units have no signed permissions yet');

        $first->forceFill(['permissions_at' => now()])->save();
        $this->overview($this->team)->assertSee('One teaching unit has no signed permissions yet');

        $second->forceFill(['permissions_at' => now()])->save();
        $this->overview($this->team)->assertDontSee('signed permissions yet');
    }

    public function test_nothing_waits_shows_the_empty_text_for_the_lecture_team(): void
    {
        $this->overview($this->team)->assertOk()->assertSee('Nothing waits for you at the moment.');
    }

    public function test_an_owner_name_with_markup_is_escaped(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $owner = User::factory()->create(['first_name' => '<b>Invented</b>', 'last_name' => 'Owner']);
        $this->lectureIn($series, 1, 24, $this->proposal(['step' => 3, 'owner_id' => $owner->id]));

        $this->overview($this->team)->assertOk()
            ->assertSee('&lt;b&gt;Invented&lt;/b&gt;', false)
            ->assertDontSee('<b>Invented</b>', false);
    }

    public function test_an_admin_sees_the_teaching_lines_and_the_tile_beside_the_others(): void
    {
        $this->everyLine();
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $response = $this->overview($admin)->assertOk()->assertSee('<span>Proposals to answer</span>', false);
        foreach (self::LINE_PIECES as $piece) {
            $response->assertSee($piece);
        }
    }

    public function test_the_lecture_team_sees_every_line_and_the_tile(): void
    {
        $this->everyLine();

        $response = $this->overview($this->team)->assertOk()->assertSee('<span>Proposals to answer</span>', false);
        foreach (self::LINE_PIECES as $piece) {
            $response->assertSee($piece);
        }
    }
}
