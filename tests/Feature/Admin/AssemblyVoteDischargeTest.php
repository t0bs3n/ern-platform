<?php

namespace Tests\Feature\Admin;

use App\Assembly\Eligibility;
use App\Assembly\VoteTopic;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R8-36: the board is left out of the vote on its own discharge, fixed when the vote opens. Invented members only. */
class AssemblyVoteDischargeTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
        $this->assembly = $this->assembly(Assembly::OPEN);
    }

    private function entry(string $name, ?User $user = null, ?string $until = null, string $group = 'board'): TeamMember
    {
        $entry = (new TeamMember)->forceFill([
            'group' => $group, 'name' => $name, 'role_title' => 'Board Member', 'position' => 9, 'affiliation' => 'Example Institute (example)',
            'user_id' => $user?->id, 'term_from' => '2024-03-01', 'term_until' => $until,
        ]);
        $entry->save();

        return $entry;
    }

    private function discharge(string $status = AssemblyVote::DRAFT): AssemblyVote
    {
        return $this->vote($this->assembly, $status, ['topic' => 'discharge', 'title' => 'Discharge of the board (invented)']);
    }

    private function open(AssemblyVote $vote): void
    {
        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/open'))->assertSessionHasNoErrors();
    }

    /** @return list<int> */
    private function rows(AssemblyVote $vote, ?bool $board = null): array
    {
        $query = DB::table('assembly_vote_exclusions')->where('vote_id', $vote->id);
        if ($board !== null) {
            $query->where('board', $board);
        }

        return $query->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_the_topic_is_simple_always_offered_and_leaves_out_the_board(): void
    {
        $this->assertSame('simple', VoteTopic::Discharge->majority());
        $this->assertTrue(VoteTopic::Discharge->leavesOutBoard());
        $this->assertFalse(VoteTopic::General->leavesOutBoard());
        $this->assertFalse(VoteTopic::Discharge->needsSubject());
        $this->assertContains(VoteTopic::Discharge, VoteTopic::offeredFor($this->assembly(Assembly::INVITED)));
        $vote = $this->addQuestion($this->assembly, ['topic' => 'discharge']);
        $this->assertSame(['discharge', 'simple'], [$vote->topic, $vote->majority]);
        $this->actingAs($this->admin)->get($this->base($this->assembly).'/new?kind=question')->assertSee('Discharge of the board')
            ->assertSee('Board members linked to an account are left out by themselves when the vote opens.');
    }

    public function test_opening_stores_the_current_board_marked_board(): void
    {
        $anna = $this->named('Anna', 'Alpha');
        $ben = $this->named('Ben', 'Beta');
        $past = $this->named('Pat', 'Past');
        $other = $this->named('Otto', 'Other');
        $this->entry('Anna', $anna);
        $this->entry('Ben', $ben, now()->addMonth()->toDateString());
        $this->entry('Pat', $past, now()->subDay()->toDateString());
        $this->entry('Ola', $other, null, 'team');
        $vote = $this->discharge();

        $this->open($vote);

        $this->assertSame([$anna->id, $ben->id], $this->rows($vote, true));
        $this->assertSame([$anna->id, $ben->id], $this->rows($vote));
        $this->assertSame('open', $vote->fresh()->status);
    }

    public function test_a_manual_row_for_a_board_member_becomes_a_board_row(): void
    {
        $anna = $this->named('Anna', 'Alpha');
        $cora = $this->named('Cora', 'Gamma');
        $this->entry('Anna', $anna);
        $vote = $this->discharge();
        DB::table('assembly_vote_exclusions')->insert([['vote_id' => $vote->id, 'user_id' => $anna->id], ['vote_id' => $vote->id, 'user_id' => $cora->id]]);

        $this->open($vote);

        $this->assertSame([$anna->id], $this->rows($vote, true));
        $this->assertSame([$cora->id], $this->rows($vote, false));
    }

    public function test_other_topics_store_no_board_rows(): void
    {
        $this->entry('Anna', $this->named('Anna', 'Alpha'));
        $vote = $this->vote($this->assembly, AssemblyVote::DRAFT);

        $this->open($vote);

        $this->assertSame([], $this->rows($vote));
    }

    public function test_a_board_change_after_opening_changes_nothing(): void
    {
        $anna = $this->voter($this->assembly, ['first_name' => 'Anna', 'last_name' => 'Alpha']);
        $ben = $this->voter($this->assembly, ['first_name' => 'Ben', 'last_name' => 'Beta']);
        $entry = $this->entry('Anna', $anna);
        $vote = $this->discharge();
        $this->open($vote);
        $eligibility = new Eligibility;
        $this->assertSame([$ben->id], $eligibility->entitled($vote->fresh())->pluck('id')->all());

        // Anna leaves the board and Ben joins it after the vote opened: nobody changes.
        $entry->forceFill(['term_until' => now()->subDay()->toDateString()])->save();
        $this->entry('Ben', $ben);

        $this->assertSame([$ben->id], $eligibility->entitled($vote->fresh())->pluck('id')->all());
        $this->assertSame(Eligibility::BOARD, $eligibility->check($anna, $vote->fresh()));
        $this->assertNull($eligibility->check($ben, $vote->fresh()));
    }

    public function test_the_reasons_a_board_member_a_manual_row_and_a_voter_see(): void
    {
        $board = $this->voter($this->assembly);
        $manual = $this->voter($this->assembly);
        $fine = $this->voter($this->assembly);
        $this->entry('Anna', $board);
        $vote = $this->discharge();
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $vote->id, 'user_id' => $manual->id]);
        $this->open($vote);
        $vote = $vote->fresh();
        $eligibility = new Eligibility;

        $this->assertSame('Board members do not vote on the discharge of the board.', $eligibility->check($board, $vote));
        $this->assertSame('You are left out of this vote.', $eligibility->check($manual, $vote));
        $this->assertNull($eligibility->check($fine, $vote));
        $this->assertSame([$fine->id], $eligibility->entitled($vote)->pluck('id')->all());
    }

    public function test_a_draft_counts_the_board_out_of_m_and_entitled_agrees_with_check(): void
    {
        $board = $this->voter($this->assembly);
        $fine = $this->voter($this->assembly);
        $this->entry('Anna', $board);
        $draft = $this->discharge();

        $this->assertSame([$fine->id], (new Eligibility)->entitled($draft)->pluck('id')->all());
        $this->assertSame(1, $this->actingAs($this->admin)->get($this->path($this->assembly, $draft))->viewData('entitledNow'));

        $this->open($draft);
        $open = $draft->fresh();
        foreach ([$board, $fine] as $member) {
            $this->assertSame((new Eligibility)->check($member, $open) === null, in_array($member->id, (new Eligibility)->entitled($open)->pluck('id')->all(), true));
        }
    }

    public function test_the_board_is_not_counted_in_present_count_and_the_card_names_nobody(): void
    {
        $board = $this->voter($this->assembly, ['first_name' => 'Anna', 'last_name' => 'Boardmember']);
        $fine = $this->voter($this->assembly);
        $this->entry('Anna', $board);
        $vote = $this->discharge();
        $this->open($vote);
        $this->actingAs($fine)->post('/members/assemblies/'.$this->assembly->id.'/votes/'.$vote->id.'/ballot', ['ballot_end' => 'end', 'ballot_answer' => 'yes'])->assertRedirect();

        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/close'))->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertSame(1, $vote->present_count);
        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk();
        $page->assertSee('Board members did not vote on the discharge of the board.');
        $this->assertStringNotContainsString('Boardmember', view('assembly._result', ['vote' => $vote, 'candidates' => collect()])->render());
    }

    public function test_cancel_and_confirm_delete_the_board_rows(): void
    {
        $this->entry('Anna', $this->named('Anna', 'Alpha'));
        $canceled = $this->discharge();
        $this->open($canceled);
        $this->assertCount(1, $this->rows($canceled));
        $this->actingAs($this->admin)->post($this->path($this->assembly, $canceled, '/cancel'))->assertSessionHasNoErrors();
        $this->assertSame([], $this->rows($canceled));
        $this->actingAs($this->admin)->get($this->path($this->assembly, $canceled))->assertOk()->assertDontSee('Left out as board members')->assertDontSee('nobody');

        $closed = $this->discharge();
        $this->open($closed);
        $this->actingAs($this->admin)->post($this->path($this->assembly, $closed, '/close'))->assertSessionHasNoErrors();
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin)->post($this->path($this->assembly, $closed, '/confirm'))->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $closed->fresh()->status);
        $this->assertSame([], $this->rows($closed));
        $this->actingAs($this->admin)->get($this->path($this->assembly, $closed))->assertOk()->assertDontSee('Left out as board members')->assertDontSee('nobody');
    }

    public function test_the_draft_page_names_linked_members_and_lists_unlinked_entries(): void
    {
        $this->entry('Anna', $this->named('Anna', 'Alpha'));
        $this->entry('Una Unlinked (example)');
        $vote = $this->discharge();

        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk()
            ->assertSee('Left out by themselves when the vote opens: Anna Alpha.')
            ->assertSee('Not linked to an account: Una Unlinked (example). If one of them is a member, leave them out by hand below.');

        $this->open($vote);
        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))
            ->assertSee('Left out as board members when the vote opened: Anna Alpha.')->assertDontSee('Not linked to an account');
    }

    public function test_a_draft_without_board_entries_says_so_and_other_topics_have_no_card(): void
    {
        $vote = $this->discharge();
        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertSee('No board member is listed on About Us.');
        $this->actingAs($this->admin)->get($this->path($this->assembly, $this->vote($this->assembly, AssemblyVote::DRAFT, ['position' => 2])))->assertDontSee('id="board-h"', false);
    }

    public function test_leaving_out_a_board_member_by_hand_is_refused_but_others_are_allowed(): void
    {
        $board = $this->named('Anna', 'Alpha');
        $other = $this->named('Otto', 'Other');
        $this->entry('Anna', $board);
        $vote = $this->discharge();

        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/left-out'), ['member' => $board->id])
            ->assertSessionHasErrors(['vote' => 'This member is left out already.']);
        $this->assertSame([], $this->rows($vote));
        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/left-out'), ['member' => $other->id])->assertSessionHasNoErrors();
        $this->assertSame([$other->id], $this->rows($vote, false));
    }

    public function test_a_board_member_sees_the_board_line_and_a_posted_ballot_is_refused_and_not_stored(): void
    {
        $board = $this->voter($this->assembly);
        $fine = $this->voter($this->assembly);
        $this->entry('Anna', $board);
        $vote = $this->discharge();
        $this->open($vote);
        $address = '/members/assemblies/'.$this->assembly->id.'/votes/'.$vote->id.'/ballot';

        $this->actingAs($board)->get('/members/assemblies/'.$this->assembly->id)->assertOk()->assertSee('Board members do not vote on the discharge of the board.');
        $this->actingAs($board)->post($address, ['ballot_end' => 'end', 'ballot_answer' => 'yes'])->assertStatus(422)->assertSee('Board members do not vote on the discharge of the board.');
        $this->assertSame([0, 0], [DB::table('assembly_voters')->count(), DB::table('assembly_ballots')->count()]);
        $this->actingAs($fine)->get('/members/assemblies/'.$this->assembly->id)->assertDontSee('Board members do not vote on the discharge of the board.');
        $this->actingAs($fine)->post($address, ['ballot_end' => 'end', 'ballot_answer' => 'yes'])->assertRedirect();
        $this->assertSame(1, DB::table('assembly_voters')->count());
    }

    public function test_wrong_roles_cannot_open_a_discharge_vote_and_a_guest_is_sent_to_sign_in(): void
    {
        $this->entry('Anna', $this->named('Anna', 'Alpha'));
        $vote = $this->discharge();

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->actingAs(User::factory()->withRoles(...$roles)->create())->post($this->path($this->assembly, $vote, '/open'))->assertForbidden();
        }
        auth()->logout();
        $this->post($this->path($this->assembly, $vote, '/open'))->assertRedirect('/members/sign-in');

        $this->assertSame('draft', $vote->fresh()->status);
        $this->assertSame([], $this->rows($vote));
    }
}
