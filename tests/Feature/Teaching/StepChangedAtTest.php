<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\User;
use App\Teaching\ManualProposal;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalSpeaker;
use App\Teaching\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-26: `step_changed_at` is the time of the last change of step or outcome, and nothing else moves it. */
class StepChangedAtTest extends TestCase
{
    use RefreshDatabase;

    private const THEN = '2027-01-10 09:00:00';

    private function at(LectureProposal $p): string
    {
        return $p->fresh()->step_changed_at->format('Y-m-d H:i:s');
    }

    private function old(array $attrs = []): LectureProposal
    {
        Carbon::setTestNow(Carbon::parse(self::THEN, 'UTC'));
        $p = LectureProposal::factory()->create($attrs + ['step' => 1]);
        Carbon::setTestNow(Carbon::parse('2027-06-01 10:00:00', 'UTC'));

        return $p;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_set_when_a_proposal_is_made(): void
    {
        Carbon::setTestNow(Carbon::parse(self::THEN, 'UTC'));

        $this->assertSame(self::THEN, $this->at(LectureProposal::factory()->create()));
    }

    public function test_it_is_set_when_added_by_hand(): void
    {
        Carbon::setTestNow(Carbon::parse(self::THEN, 'UTC'));
        $actor = User::factory()->withRoles(Role::LectureTeam)->create();

        [$p] = ManualProposal::add(['name' => 'Invented Person', 'email' => 'invented@example.test', 'title' => 'An invented title', 'description' => 'An invented text.', 'level' => 'Master', 'format' => LectureProposal::FORMATS[0]], 2, null, $actor->id);

        $this->assertSame(self::THEN, $this->at($p));
    }

    public function test_it_moves_on_next_back_outcome_and_reopen(): void
    {
        $p = $this->old();
        $now = '2027-06-01 10:00:00';

        ProposalWorkflow::next($p->id, '1', '', null);
        $this->assertSame($now, $this->at($p));

        Carbon::setTestNow(Carbon::parse('2027-06-02 10:00:00', 'UTC'));
        ProposalWorkflow::back($p->id, '2', '', null);
        $this->assertSame('2027-06-02 10:00:00', $this->at($p));

        Carbon::setTestNow(Carbon::parse('2027-06-03 10:00:00', 'UTC'));
        ProposalWorkflow::setOutcome($p->id, '1', '', 'deferred', null);
        $this->assertSame('2027-06-03 10:00:00', $this->at($p));

        Carbon::setTestNow(Carbon::parse('2027-06-04 10:00:00', 'UTC'));
        ProposalWorkflow::reopen($p->id, '1', 'deferred', null);
        $this->assertSame('2027-06-04 10:00:00', $this->at($p));
    }

    public function test_it_moves_on_revise_and_withdraw(): void
    {
        $p = $this->old(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => '2027-02-01 10:00:00']);
        ProposalSpeaker::revise($p, ['title' => 'An invented new title', 'description' => 'An invented text.', 'level' => 'Master', 'format' => LectureProposal::FORMATS[0]], null);
        $this->assertSame('2027-06-01 10:00:00', $this->at($p));

        $q = $this->old(['step' => 2]);
        Carbon::setTestNow(Carbon::parse('2027-07-01 10:00:00', 'UTC'));
        $this->assertTrue(ProposalSpeaker::withdraw($q, null));
        $this->assertSame('2027-07-01 10:00:00', $this->at($q));
    }

    public function test_it_is_not_moved_by_link_renewal_contact_notes_owner_feedback_permissions_or_materials(): void
    {
        $p = $this->old();
        $owner = User::factory()->withRoles(Role::LectureTeam)->create();

        ProposalLink::issue($p);
        $p->refresh()->forceFill(['email' => 'changed@example.test', 'name' => 'Changed Invented'])->save();
        ProposalWorkflow::setOwner($p->id, $owner->id, null);
        $p->refresh()->forceFill(['internal_notes' => 'invented note'])->save();
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $p->id]);
        $p->refresh()->forceFill(['perm_recording' => true, 'permissions_at' => now(), 'mat_reading' => 'x', 'materials_changed_at' => now()])->save();

        $this->assertSame(self::THEN, $this->at($p));
    }

    public function test_the_migration_fills_existing_rows_from_updated_at(): void
    {
        $p = LectureProposal::factory()->create();
        DB::table('lecture_proposals')->where('id', $p->id)->update(['updated_at' => '2026-05-05 08:00:00', 'created_at' => '2026-01-01 08:00:00']);
        $path = 'database/migrations/2026_12_19_100000_add_step_changed_at_to_lecture_proposals.php';
        $migration = require base_path($path);

        $migration->down();
        $migration->up();

        $this->assertSame('2026-05-05 08:00:00', $this->at($p));
    }
}
