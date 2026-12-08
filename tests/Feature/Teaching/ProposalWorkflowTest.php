<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\ProgramDates;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-17: the eight steps, the outcomes and reopening, with the stale check and the rules under the row lock. */
class ProposalWorkflowTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    private function url(LectureProposal $proposal, string $action = ''): string
    {
        return '/admin/teaching/proposals/'.$proposal->id.($action === '' ? '' : '/'.$action);
    }

    /** The hidden fields of the page, as the page would send them. */
    private function seen(LectureProposal $proposal, array $more = []): array
    {
        return ['at_step' => (string) $proposal->step, 'at_outcome' => (string) $proposal->outcome] + $more;
    }

    private function act(LectureProposal $proposal, string $action, array $body)
    {
        return $this->actingAs($this->team)->post($this->url($proposal, $action), $body);
    }

    public function test_move_forward_through_the_steps_and_log(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);
        TeachingUnit::factory()->ready()->create(['lecture_proposal_id' => $proposal->id]);

        foreach (range(0, 6) as $step) {
            $this->act($proposal, 'next', $this->seen($proposal->fresh()))->assertRedirect($this->url($proposal))
                ->assertSessionHas('status', 'Moved to: '.LectureProposal::STEPS[$step + 1].'.'.($step + 1 === 3 ? ProgramDates::NO_FREE_DATE : ''));
        }
        $this->assertSame(7, (int) $proposal->fresh()->step);
        $lines = TeachingLog::where('lecture_proposal_id', $proposal->id)->orderBy('id')->get();
        $this->assertSame(['1 to 2', '2 to 3', '3 to 4', '4 to 5', '5 to 6', '6 to 7', '7 to 8'], $lines->pluck('detail')->all());
        $this->assertSame([TeachingLog::STEP], $lines->pluck('action')->unique()->all());
        $this->assertSame([$this->team->id], $lines->pluck('actor_id')->unique()->map(fn ($id) => (int) $id)->all());
    }

    public function test_move_back_and_log(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 3]);

        $this->act($proposal, 'back', $this->seen($proposal))->assertRedirect($this->url($proposal))->assertSessionHas('status', 'Moved back to: Selected.');

        $this->assertSame(2, (int) $proposal->fresh()->step);
        $this->assertSame('4 to 3', TeachingLog::where('lecture_proposal_id', $proposal->id)->sole()->detail);
    }

    public function test_no_move_back_from_the_first_step_and_none_forward_from_the_last(): void
    {
        $first = LectureProposal::factory()->create(['step' => 0]);
        $last = LectureProposal::factory()->create(['step' => 7]);

        $this->act($first, 'back', $this->seen($first))->assertSessionHasErrors(['proposal' => ProposalWorkflow::NOT_POSSIBLE]);
        $this->act($last, 'next', $this->seen($last))->assertSessionHasErrors(['proposal' => ProposalWorkflow::NOT_POSSIBLE]);

        $this->assertSame([0, 7], [(int) $first->fresh()->step, (int) $last->fresh()->step]);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_no_move_with_an_outcome(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 2, 'outcome' => 'deferred', 'outcome_at' => now()]);

        foreach (['next', 'back'] as $action) {
            $this->act($proposal, $action, $this->seen($proposal))->assertSessionHasErrors('proposal');
        }
        $this->assertSame(2, (int) $proposal->fresh()->step);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_last_step_needs_a_public_ready_unit(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 6]);
        $refused = 'Publish the teaching unit first.';

        // No unit.
        $this->act($proposal, 'next', $this->seen($proposal))->assertSessionHasErrors(['proposal' => $refused]);
        // A draft, a recording only, a ready unit without the recording permission, a ready unit with a withheld title.
        $unit = TeachingUnit::factory()->create(['lecture_proposal_id' => $proposal->id]);
        $this->act($proposal, 'next', $this->seen($proposal))->assertSessionHasErrors(['proposal' => $refused]);
        $unit->forceFill(['status' => TeachingUnit::RECORDING, 'permission_recording' => true, 'version_minor' => 0, 'published_at' => now()])->save();
        $this->act($proposal, 'next', $this->seen($proposal))->assertSessionHasErrors(['proposal' => $refused]);
        $unit->forceFill(['status' => TeachingUnit::READY, 'permission_recording' => false])->save();
        $this->act($proposal, 'next', $this->seen($proposal))->assertSessionHasErrors(['proposal' => $refused]);
        $this->assertSame(6, (int) $proposal->fresh()->step);
        $this->assertSame(0, TeachingLog::count());

        // Public and ready: it passes.
        $unit->forceFill(['permission_recording' => true])->save();
        $this->act($proposal, 'next', $this->seen($proposal))->assertSessionHas('status', 'Moved to: Teaching unit published.');
        $this->assertSame(7, (int) $proposal->fresh()->step);
    }

    public function test_a_stale_step_is_refused_and_nothing_changes(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 2]);
        $page = $this->seen($proposal);
        $proposal->forceFill(['step' => 3])->save();

        foreach (['next', 'back'] as $action) {
            $this->act($proposal, $action, $page)->assertRedirect($this->url($proposal))->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        }
        $this->act($proposal, 'outcome', $page + ['outcome' => 'withdrawn'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->assertSame(3, (int) $proposal->fresh()->step);
        $this->assertNull($proposal->fresh()->outcome);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_stale_outcome_is_refused_when_the_speaker_withdrew_in_between(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);
        $page = $this->seen($proposal);
        $proposal->forceFill(['outcome' => 'withdrawn', 'outcome_at' => now()])->save();

        $this->act($proposal, 'next', $page)->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->act($proposal, 'outcome', $page + ['outcome' => 'declined'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->assertSame('withdrawn', $proposal->fresh()->outcome);
        $this->assertSame(1, (int) $proposal->fresh()->step);
    }

    public function test_a_forged_list_or_missing_hidden_field_gives_the_message_not_an_error_page(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        foreach ([['at_step' => ['1'], 'at_outcome' => ''], ['at_step' => '1', 'at_outcome' => ['x']], ['at_step' => 'abc'], [], ['at_step' => '9']] as $body) {
            $this->act($proposal, 'next', $body)->assertRedirect($this->url($proposal))->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        }
        $this->assertSame(1, (int) $proposal->fresh()->step);
    }

    /** @return array<string, array{int, string, bool}> */
    public static function outcomesByStep(): array
    {
        $allowed = [
            0 => ['needs_changes', 'declined', 'deferred', 'withdrawn'],
            1 => ['needs_changes', 'declined', 'deferred', 'withdrawn'],
            2 => ['deferred', 'withdrawn'],
            3 => ['canceled', 'deferred', 'withdrawn'],
            4 => ['canceled', 'deferred', 'withdrawn'],
            5 => ['canceled', 'deferred', 'withdrawn'],
            6 => ['canceled', 'deferred', 'withdrawn'],
            7 => ['canceled', 'deferred', 'withdrawn'],
        ];
        $cases = [];
        foreach ($allowed as $step => $list) {
            foreach (LectureProposal::OUTCOMES as $outcome) {
                $cases['step '.($step + 1).' '.$outcome] = [$step, $outcome, in_array($outcome, $list, true)];
            }
        }

        return $cases;
    }

    #[DataProvider('outcomesByStep')]
    public function test_outcomes_allowed_and_refused_per_step(int $step, string $outcome, bool $allowed): void
    {
        $proposal = LectureProposal::factory()->create(['step' => $step]);

        $response = $this->act($proposal, 'outcome', $this->seen($proposal, ['outcome' => $outcome]))->assertRedirect($this->url($proposal));
        $proposal->refresh();
        if ($allowed) {
            $response->assertSessionHasNoErrors();
            $this->assertSame($outcome, $proposal->outcome);
            $this->assertNotNull($proposal->outcome_at);
            $this->assertSame($step, (int) $proposal->step);
        } else {
            $response->assertSessionHasErrors(['outcome' => 'This outcome is not possible at this step.']);
            $this->assertNull($proposal->outcome);
            $this->assertNull($proposal->outcome_at);
            $this->assertSame(0, TeachingLog::count());
        }
    }

    public function test_an_outcome_sets_outcome_at_and_logs_the_key_only(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->act($proposal, 'outcome', $this->seen($proposal, ['outcome' => 'declined']))
            ->assertSessionHas('status', 'Outcome set: Declined. The speaker sees it in “My lectures”.');

        $line = TeachingLog::where('lecture_proposal_id', $proposal->id)->sole();
        $this->assertSame([TeachingLog::OUTCOME, 'declined', $this->team->id], [$line->action, $line->detail, (int) $line->actor_id]);
    }

    public function test_an_unknown_or_missing_outcome_is_refused(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        foreach ([['outcome' => 'selected'], ['outcome' => ['declined']], []] as $more) {
            $this->act($proposal, 'outcome', $this->seen($proposal, $more))->assertRedirect($this->url($proposal))->assertSessionHasErrors(['outcome' => 'Please choose one.']);
        }
        $this->assertNull($proposal->fresh()->outcome);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_reopen_clears_the_outcome_keeps_the_step_and_logs(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 2, 'outcome' => 'deferred', 'outcome_at' => now()]);

        $this->act($proposal, 'reopen', $this->seen($proposal))->assertRedirect($this->url($proposal))->assertSessionHas('status', 'The proposal is open again.');

        $proposal->refresh();
        $this->assertNull($proposal->outcome);
        $this->assertNull($proposal->outcome_at);
        $this->assertSame(2, (int) $proposal->step);
        $line = TeachingLog::where('lecture_proposal_id', $proposal->id)->sole();
        $this->assertSame([TeachingLog::REOPENED, 'deferred'], [$line->action, $line->detail]);
    }

    public function test_reopen_without_an_outcome_is_refused(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 2]);

        $this->act($proposal, 'reopen', $this->seen($proposal))->assertSessionHasErrors('proposal');
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_withdrawal_by_the_speaker_can_be_reopened(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw']);
        $proposal->refresh();
        $this->assertSame('withdrawn', $proposal->outcome);

        $this->act($proposal, 'reopen', $this->seen($proposal))->assertSessionHasNoErrors();
        $this->assertNull($proposal->fresh()->outcome);
    }

    public function test_a_posted_step_or_outcome_value_cannot_jump_steps(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);

        $this->act($proposal, 'next', $this->seen($proposal, ['step' => 7, 'outcome' => 'declined', 'owner_id' => 5]))->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame(1, (int) $proposal->step);
        $this->assertNull($proposal->outcome);
        $this->assertNull($proposal->owner_id);
    }

    public function test_what_the_speaker_sees_after_each_change(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 0]);
        $link = '/teaching/my-lectures/'.$token;

        $this->get($link)->assertSee('Proposed')->assertSee('Withdraw this proposal');
        $this->act($proposal, 'next', $this->seen($proposal));
        $this->act($proposal->fresh(), 'next', $this->seen($proposal->fresh()));
        $this->act($proposal->fresh(), 'next', $this->seen($proposal->fresh()));
        $this->get($link)->assertSee('Scheduled')->assertDontSee('Withdraw this proposal');

        $proposal = LectureProposal::factory()->create(['step' => 1]);
        $other = '/teaching/my-lectures/'.ProposalLink::issue($proposal);
        $this->act($proposal, 'outcome', $this->seen($proposal, ['outcome' => 'needs_changes']));
        $this->get($other)->assertSee('Needs changes')->assertSee('The lecture team asks you to revise the proposal.')->assertSee('Send the revised proposal');
        $this->act($proposal->fresh(), 'reopen', $this->seen($proposal->fresh()));
        $this->get($other)->assertSee('Under review')->assertDontSee('The lecture team asks you to revise the proposal.')->assertDontSee('Send the revised proposal');
        $this->act($proposal->fresh(), 'outcome', $this->seen($proposal->fresh(), ['outcome' => 'declined']));
        $this->get($other)->assertSee('Declined')->assertDontSee('Withdraw this proposal');
    }

    public function test_a_change_leaves_the_public_pages_unchanged(): void
    {
        Publication::factory()->create();
        $proposal = LectureProposal::factory()->create(['step' => 1, 'title' => 'An invented secret title']);
        $this->actingAs($this->team);
        $before = [$this->get('/teaching')->getContent(), $this->get('/database')->getContent()];

        $this->act($proposal, 'next', $this->seen($proposal));
        $this->act($proposal->fresh(), 'outcome', $this->seen($proposal->fresh(), ['outcome' => 'withdrawn']));

        $this->assertSame($before, [$this->get('/teaching')->getContent(), $this->get('/database')->getContent()]);
        $this->assertStringNotContainsString('An invented secret title', $before[0]);
    }

    public function test_no_mail_is_sent(): void
    {
        Mail::fake();
        $proposal = LectureProposal::factory()->create(['step' => 0]);

        $this->act($proposal, 'next', $this->seen($proposal));
        $this->act($proposal->fresh(), 'outcome', $this->seen($proposal->fresh(), ['outcome' => 'withdrawn']));
        $this->act($proposal->fresh(), 'reopen', $this->seen($proposal->fresh()));

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_log_lines_hold_no_title_name_address_or_note(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0, 'title' => 'Invented-Title-X', 'name' => 'Invented-Name-X', 'email' => 'invented-x@example.test', 'internal_notes' => 'Invented-Note-X']);

        $this->act($proposal, 'next', $this->seen($proposal));
        $this->act($proposal->fresh(), 'outcome', $this->seen($proposal->fresh(), ['outcome' => 'declined']));
        $this->act($proposal->fresh(), 'reopen', $this->seen($proposal->fresh()));

        $dump = json_encode(DB::table('teaching_log')->get());
        $this->assertSame(3, TeachingLog::count());
        foreach (['Invented-Title-X', 'Invented-Name-X', 'invented-x', 'Invented-Note-X'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $dump);
        }
    }
}
