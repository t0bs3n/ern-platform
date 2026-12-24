<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitDraft;
use App\Teaching\UnitFromProposal;
use App\Teaching\UnitPermissions;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-24: "Create the teaching unit" from a proposal. All people and titles are invented. */
class UnitFromProposalTest extends TestCase
{
    use MakesProgram;
    use MakesProposalUnits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProposalUnits();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_library_lists_proposals_from_materials_in_preparation_without_a_unit(): void
    {
        $this->proposalAtMaterials(['title' => 'Listed at four']);
        $this->proposalAtMaterials(['title' => 'Listed at five', 'step' => 5]);
        $this->proposalAtMaterials(['title' => 'Too early at three', 'step' => 3]);
        $this->proposalAtMaterials(['title' => 'Declined at four', 'outcome' => 'declined']);
        $hasUnit = $this->proposalAtMaterials(['title' => 'Already has a unit']);
        TeachingUnit::factory()->create(['title' => 'The unit of the other one'])->forceFill(['lecture_proposal_id' => $hasUnit->id])->save();

        $page = $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk();
        $page->assertSee('Listed at four')->assertSee('Listed at five')
            ->assertDontSee('Too early at three')->assertDontSee('Declined at four')->assertDontSee('Already has a unit')
            ->assertSee('Materials in preparation')->assertSee('Ready for live delivery')
            ->assertSee('Create the teaching unit')
            ->assertSee('Speakers update their own material in “My lectures”. It goes public only after the lecture team has accepted it here.');
        $html = $page->getContent();
        $this->assertLessThan(strpos($html, 'The unit of the other one'), strpos($html, 'Listed at four'), 'proposals come above the units');
        $this->assertSame(2, substr_count($html, 'action="'.url('/admin/teaching/proposals/').'/'), 'one button per proposal without a unit');
    }

    public function test_titles_with_markup_are_escaped_in_the_library(): void
    {
        $this->proposalAtMaterials(['title' => '<script>alert(1)</script> & "quoted"']);

        $page = $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk();
        $page->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_creating_fills_the_draft_with_title_name_level_and_outcomes(): void
    {
        $proposal = $this->proposalAtMaterials(['description' => 'DESCRIPTION-NOT-COPIED']);

        $this->createUnit($proposal)->assertSessionHasNoErrors()
            ->assertRedirect('/admin/teaching/units/'.TeachingUnit::query()->value('id'))
            ->assertSessionHas('status', 'The teaching unit is created from the proposal. Nothing is public until you publish.');

        $unit = TeachingUnit::firstOrFail();
        $this->assertSame($proposal->id, $unit->lecture_proposal_id);
        $this->assertSame(TeachingUnit::DRAFT, $unit->status);
        $this->assertSame('An invented lecture on tidy things', $unit->title);
        $this->assertSame(['', '', ''], [$unit->speaker_line, $unit->topic, $unit->level]);
        $this->assertNull($unit->version_minor);
        $this->assertNull($unit->published_at);

        $draft = $unit->draft;
        $this->assertSame('An invented lecture on tidy things', $draft['title']);
        $this->assertSame('Zora Invented', $draft['speaker_line']);
        $this->assertSame('Master', $draft['level']);
        $this->assertSame("Explain an invented idea\nCompare two invented cases", $draft['outcomes']);
        $this->assertStringNotContainsString('DESCRIPTION-NOT-COPIED', json_encode($draft).json_encode($unit->getAttributes()));
        $this->assertNotNull($unit->draft_saved_at);
        $this->assertSame($this->team->id, $unit->draft_saved_by);

        // Nothing is public.
        $this->assertSame(0, TeachingUnit::public()->count());
        $this->get('/teaching/'.$unit->slug)->assertNotFound();
        $this->get('/teaching')->assertDontSee('An invented lecture on tidy things');
    }

    public function test_the_institution_is_never_copied_into_the_speaker_line(): void
    {
        $proposal = $this->proposalAtMaterials(['expertise' => 'EXPERTISE-NOT-COPIED']);

        $unit = $this->unitFor($proposal);

        $this->assertSame($proposal->name, $unit->draft['speaker_line']);
        $this->assertStringNotContainsString('EXPERTISE-NOT-COPIED', json_encode($unit->draft));
    }

    public function test_creating_copies_the_permissions_with_source_online_time_and_version(): void
    {
        $unit = $this->unitFor($this->proposalAtMaterials(['perm_slides_adapt' => true]));

        $this->assertTrue($unit->permission_recording);
        $this->assertTrue($unit->permission_slides_share);
        $this->assertTrue($unit->permission_slides_adapt);
        $this->assertSame(TeachingUnit::SOURCE_ONLINE, $unit->permissions_source);
        $this->assertSame(Carbon::parse('2026-12-01 09:00:00', 'UTC')->getTimestamp(), $unit->permissions_at->getTimestamp());
        $this->assertSame('b-2026-12-21', $unit->permissions_text_version);
        $this->assertNull($unit->permission_withdrawn_at);
        $this->assertSame(1, TeachingLog::where('action', TeachingLog::PERMISSIONS)->count());
    }

    /** R3-36: a permission the lecture team recorded from a paper never turns into one given in "My lectures". */
    public function test_a_permission_on_paper_stays_one_when_the_unit_is_made_again(): void
    {
        $proposal = $this->proposalAtMaterials(['perm_recording' => false, 'perm_slides_share' => false]);
        $unit = $this->unitFor($proposal);
        $wanted = ['permission_recording' => true, 'permission_slides_share' => true, 'permission_slides_adapt' => false];
        $this->assertSame([], UnitPermissions::change($unit, $wanted, now()->toDateString(), false)['errors']);
        SpeakerPermissions::mirrorFromUnit($proposal->refresh(), $unit->refresh());
        $this->assertSame(TeachingUnit::SOURCE_PAPER, $proposal->refresh()->permissions_source);
        TeachingUnit::query()->whereKey($unit->id)->delete();

        $again = $this->unitFor($proposal);

        $this->assertTrue($again->permission_recording);
        $this->assertSame(TeachingUnit::SOURCE_PAPER, $again->permissions_source);
    }

    public function test_creating_copies_the_withdrawal_time_so_the_team_cannot_give_it_back(): void
    {
        $proposal = $this->proposalAtMaterials(['perm_recording' => false, 'perm_slides_share' => false, 'permission_withdrawn_at' => '2026-12-05 10:00:00']);

        $unit = $this->unitFor($proposal);

        $this->assertSame(Carbon::parse('2026-12-05 10:00:00', 'UTC')->getTimestamp(), $unit->permission_withdrawn_at->getTimestamp());
        // The rule of R3-05: after an online withdrawal only an admin with a later paper date can give it back.
        $result = UnitPermissions::change($unit, ['permission_recording' => true, 'permission_slides_share' => false, 'permission_slides_adapt' => false], '2026-12-07', false);
        $this->assertSame(['permissions' => UnitPermissions::WITHDRAWN], $result['errors']);
    }

    public function test_creating_without_any_permission_leaves_no_source(): void
    {
        $proposal = $this->proposalAtMaterials([
            'perm_recording' => false, 'perm_slides_share' => false, 'perm_slides_adapt' => false,
            'permissions_at' => null, 'permissions_text_version' => null,
        ]);

        $unit = $this->unitFor($proposal);

        $this->assertNull($unit->permissions_source);
        $this->assertNull($unit->permissions_at);
        $this->assertNull($unit->permissions_text_version);
        $this->assertFalse($unit->permission_recording);
        $this->assertSame(0, TeachingLog::where('action', TeachingLog::PERMISSIONS)->count());
    }

    public function test_creating_links_the_proposal_and_its_lecture_also_when_the_lecture_is_past(): void
    {
        $series = $this->seriesWithLectures(2020, 2, true);
        $proposal = $this->scheduled($series, 1, ['step' => 4]);
        $other = $this->scheduled($series, 2, ['step' => 4]);

        $unit = $this->unitFor($proposal);

        $this->assertSame($unit->id, $this->lectureOf($series, 1)->teaching_unit_id);
        $this->assertNull($this->lectureOf($series, 2)->teaching_unit_id);
        $this->assertSame($proposal->id, $unit->lecture_proposal_id);
        $this->assertSame($proposal->id, $this->lectureOf($series, 1)->proposal_id);
        $this->assertSame($other->id, $this->lectureOf($series, 2)->proposal_id);
    }

    public function test_a_proposal_without_a_lecture_gets_a_unit_and_no_lecture_link(): void
    {
        $series = $this->seriesWithLectures(2031, 1);
        $proposal = $this->proposalAtMaterials();

        $this->unitFor($proposal);

        $this->assertNull($this->lectureOf($series, 1)->teaching_unit_id);
    }

    public function test_a_second_unit_from_the_same_proposal_is_refused(): void
    {
        $proposal = $this->proposalAtMaterials();
        $this->unitFor($proposal);
        $logs = TeachingLog::count();

        $this->createUnit($proposal)->assertRedirect('/admin/teaching/library')
            ->assertSessionHasErrors(['unit' => 'This proposal has a teaching unit already.']);

        $this->assertSame(1, TeachingUnit::count());
        $this->assertSame($logs, TeachingLog::count());
    }

    public function test_a_unit_that_exists_by_other_means_also_refuses(): void
    {
        $proposal = $this->proposalAtMaterials();
        $other = TeachingUnit::factory()->create();
        DB::table('teaching_units')->where('id', $other->id)->update(['lecture_proposal_id' => $proposal->id]);

        $this->createUnit($proposal)->assertSessionHasErrors(['unit' => UnitFromProposal::HAS_UNIT]);

        $this->assertSame(1, TeachingUnit::count());
    }

    public function test_a_competing_unit_made_after_the_check_is_refused_and_nothing_else_is_written(): void
    {
        $proposal = $this->proposalAtMaterials();
        $logs = TeachingLog::count();
        $fired = false;
        // A second press at the same moment: the other unit lands after the exists() check, before ours is saved.
        TeachingUnit::creating(function () use ($proposal, &$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            DB::table('teaching_units')->insert([
                'title' => 'The competing invented unit', 'slug' => 'the-competing-invented-unit', 'status' => TeachingUnit::DRAFT,
                'speaker_line' => '', 'topic' => '', 'level' => '', 'lecture_proposal_id' => $proposal->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->createUnit($proposal)->assertRedirect('/admin/teaching/library')
            ->assertSessionHasErrors(['unit' => 'This proposal has a teaching unit already.']);

        $this->assertTrue($fired);
        // The competing row was inserted inside our own transaction, so the refusal rolls it back with everything else.
        $this->assertSame(0, TeachingUnit::count());
        $this->assertSame($logs, TeachingLog::count());
    }

    public function test_a_refusal_message_is_shown_on_the_library_page(): void
    {
        $proposal = $this->proposalAtMaterials();
        $this->unitFor($proposal);

        $this->actingAs($this->team)->followingRedirects()->post('/admin/teaching/proposals/'.$proposal->id.'/unit')
            ->assertOk()->assertSee('This proposal has a teaching unit already.');
    }

    public function test_a_withheld_title_has_no_create_button_in_the_library(): void
    {
        $this->proposalAtMaterials(['title' => WithheldTalks::TITLES[0].': an invented subtitle']);
        $this->proposalAtMaterials(['title' => 'A normal invented lecture']);

        $page = $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk();

        $this->assertSame(1, substr_count($page->getContent(), 'action="'.url('/admin/teaching/proposals/').'/'), 'only the normal proposal has a button');
    }

    public function test_creating_is_refused_before_materials_in_preparation_and_with_each_outcome(): void
    {
        foreach ([0, 1, 2, 3] as $step) {
            $proposal = $this->proposalAtMaterials(['step' => $step]);
            $this->createUnit($proposal)->assertSessionHasErrors(['unit' => 'A teaching unit can be created from “Materials in preparation” onward.']);
        }
        foreach (LectureProposal::OUTCOMES as $outcome) {
            $proposal = $this->proposalAtMaterials(['outcome' => $outcome]);
            $this->createUnit($proposal)->assertSessionHasErrors(['unit' => 'This proposal has an outcome. Reopen it first.']);
        }

        $this->assertSame(0, TeachingUnit::count());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_creating_is_refused_when_the_lecture_points_to_another_unit(): void
    {
        $series = $this->seriesWithLectures(2031, 1);
        $proposal = $this->scheduled($series, 1, ['step' => 4]);
        $existing = TeachingUnit::factory()->create();
        $lecture = $this->lectureOf($series, 1);
        $lecture->forceFill(['teaching_unit_id' => $existing->id])->save();

        $this->createUnit($proposal)->assertSessionHasErrors(['unit' => UnitFromProposal::LECTURE_LINKED]);

        $this->assertSame(1, TeachingUnit::count());
        $this->assertSame($existing->id, $this->lectureOf($series, 1)->teaching_unit_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_withheld_title_is_refused_and_nothing_is_written(): void
    {
        $series = $this->seriesWithLectures(2031, 1);
        $proposal = $this->scheduled($series, 1, ['step' => 4, 'title' => WithheldTalks::TITLES[0].': an invented subtitle']);

        $this->createUnit($proposal)->assertRedirect('/admin/teaching/library')->assertSessionHasErrors(['unit' => WithheldTalks::MESSAGE]);

        $this->assertSame(0, TeachingUnit::count());
        $this->assertSame(0, TeachingLog::count());
        $this->assertNull($this->lectureOf($series, 1)->teaching_unit_id);
    }

    public function test_a_speaker_permission_change_after_creating_reaches_the_unit(): void
    {
        $proposal = $this->proposalAtMaterials();
        $unit = $this->unitFor($proposal);
        $this->assertTrue($unit->permission_slides_share);

        // The speaker takes the slide permissions away in "My lectures" (R3-22), through the member route.
        $member = User::factory()->create();
        $proposal->forceFill(['user_id' => $member->id])->save();
        $stamp = SpeakerPermissions::fingerprint($proposal->fresh());
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/permissions', [
            'perm_recording' => '1', 'perm_stamp' => $stamp,
        ])->assertSessionHasNoErrors();

        $fresh = $unit->fresh();
        $this->assertTrue($fresh->permission_recording);
        $this->assertFalse($fresh->permission_slides_share);
        $this->assertNotNull($fresh->permission_withdrawn_at);
    }

    public function test_the_create_log_lines_hold_no_title_or_name(): void
    {
        $proposal = $this->proposalAtMaterials(['title' => 'TITLE-NOT-IN-LOG tidy', 'name' => 'NAME-NOT-IN-LOG Invented']);
        $this->unitFor($proposal);

        $this->assertGreaterThanOrEqual(3, TeachingLog::count());
        foreach (TeachingLog::all() as $line) {
            $row = json_encode($line->getAttributes());
            $this->assertStringNotContainsString('NOT-IN-LOG', $row);
            $this->assertStringNotContainsString('tidy', $row);
        }
        $created = TeachingLog::where('action', TeachingLog::UNIT_CREATED)->firstOrFail();
        $this->assertSame($this->team->id, $created->actor_id);
        $this->assertSame($proposal->id, $created->lecture_proposal_id);
        $this->assertSame('from proposal', $created->detail);
    }

    public function test_the_draft_saved_by_the_creation_is_a_normal_draft_for_the_editor(): void
    {
        $unit = $this->unitFor($this->proposalAtMaterials());

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()
            ->assertSee('Zora Invented')->assertSee('Explain an invented idea')
            ->assertSee('name="draft_saved_at" value="'.UnitDraft::stamp($unit).'"', false);
    }
}
