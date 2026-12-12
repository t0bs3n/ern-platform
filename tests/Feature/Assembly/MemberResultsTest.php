<?php

namespace Tests\Feature\Assembly;

use App\Assembly\CastBallot;
use App\Assembly\Confirm;
use App\Assembly\PageState;
use App\Assembly\VoteControl;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R8-14: the results on the member's page. Invented members only. */
class MemberResultsTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    private function page(User $as): TestResponse
    {
        return $this->actingAs($as)->get('/members/assemblies/'.$this->assembly->id);
    }

    private function closedQuestion(int $position = 1, bool $confirm = false): AssemblyVote
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => $position, 'title' => 'Budget question '.$position.' (invented)']);
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'no');
        $this->assertNull(app(VoteControl::class)->close($this->assembly, $vote, $this->admin));
        if ($confirm) {
            $this->assertNull(app(Confirm::class)->confirm($this->assembly, $vote, $this->admin));
        }

        return $vote;
    }

    public function test_results_show_to_a_member_only_after_closing(): void
    {
        $member = $this->voter($this->assembly);
        $open = $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => 1, 'title' => 'Still open (invented)']);
        app(CastBallot::class)->question($this->voter($this->assembly), $open, 'yes');
        $this->page($member)->assertOk()->assertDontSee('Results');

        app(VoteControl::class)->close($this->assembly, $open, $this->admin);

        $this->page($member)->assertSee('Results')->assertSee('Still open (invented)')->assertSee('Yes: 1, No: 0, Abstain: 0.', false)->assertSee('Passed.');
    }

    public function test_open_vote_page_holds_no_count_while_another_vote_has_a_result(): void
    {
        $this->closedQuestion(1);
        $open = $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => 2, 'title' => 'Second question (invented)']);
        $other = $this->voter($this->assembly);
        app(CastBallot::class)->question($this->voter($this->assembly), $open, 'yes');
        app(CastBallot::class)->question($this->voter($this->assembly), $open, 'yes');

        $html = $this->page($other)->assertOk()->getContent();

        // Exactly one result card, for the closed vote. The open vote has its form and no number.
        $this->assertSame(1, substr_count($html, 'data-result='));
        $this->assertSame(1, substr_count($html, 'Yes: '));
        $this->assertStringContainsString('Second question (invented)', $html);
        [, $afterOpen] = explode('Second question (invented)', $html, 2);
        $this->assertStringNotContainsString('Yes: 2', $afterOpen);
    }

    public function test_not_confirmed_yet_until_confirmed(): void
    {
        $this->closedQuestion(1);
        $member = $this->voter($this->assembly);

        $this->page($member)->assertSee('Not confirmed yet.')->assertDontSee('Recorded who has voted');

        $vote = AssemblyVote::query()->firstOrFail();
        $this->assertNull(app(Confirm::class)->confirm($this->assembly, $vote, $this->admin));

        $this->page($member)->assertDontSee('Not confirmed yet.')->assertSee('Recorded who has voted, then deleted it when the result was confirmed. The ballots were never linked to anyone.');
    }

    public function test_extraordinary_and_absent_members_see_results(): void
    {
        $this->closedQuestion(1, true);
        $extraordinary = User::factory()->extraordinary()->create();
        $absent = User::factory()->ordinary()->create();
        $left = User::factory()->ordinary()->create(['membership_end_requested_at' => now()]);
        $editor = User::factory()->withRoles(Role::Editor)->create();

        foreach ([$extraordinary, $absent, $left, $editor] as $member) {
            $this->page($member)->assertOk()->assertSee('Results')->assertSee('Budget question 1 (invented)');
        }
    }

    public function test_an_ended_account_and_a_guest_get_no_results(): void
    {
        $this->closedQuestion(1);
        $ended = User::factory()->ordinary()->create(['membership_ended_at' => now()]);

        $this->get('/members/assemblies/'.$this->assembly->id)->assertRedirect('/members/sign-in');
        $this->page($ended)->assertDontSee('Budget question 1');
    }

    public function test_candidates_show_in_results_and_on_no_public_page_or_feed(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1, 'title' => 'Chair (invented)']);
        $candidate = $this->candidate($vote, null, 'Zora Zeta (example)');
        app(CastBallot::class)->election($this->voter($this->assembly), $vote, [(string) $candidate->id]);
        app(VoteControl::class)->close($this->assembly, $vote, $this->admin);

        foreach (['/', '/about', '/news', '/events', '/database', '/members', '/feed', '/news/feed'] as $address) {
            $this->assertStringNotContainsString('Zora Zeta', (string) $this->get($address)->getContent(), $address);
        }
        $this->get('/members/assemblies/'.$this->assembly->id)->assertRedirect('/members/sign-in');

        $this->page($this->voter($this->assembly))->assertSee('Zora Zeta (example)')->assertSee('Elected');
    }

    public function test_results_come_in_the_order_the_chair_set(): void
    {
        $this->closedQuestion(2);
        $this->closedQuestion(1);

        $html = $this->page($this->voter($this->assembly))->getContent();

        $this->assertLessThan(strpos($html, 'Budget question 2 (invented)'), strpos($html, 'Budget question 1 (invented)'));
    }

    public function test_a_canceled_or_draft_vote_has_no_result(): void
    {
        $this->vote($this->assembly, AssemblyVote::CANCELED, ['title' => 'Canceled one (invented)']);
        $this->vote($this->assembly, AssemblyVote::DRAFT, ['position' => 2, 'title' => 'Draft one (invented)']);

        $this->page($this->voter($this->assembly))->assertDontSee('Canceled one')->assertDontSee('Draft one')->assertDontSee('Results');
    }

    public function test_page_state_moves_on_close_and_confirm(): void
    {
        $vote = $this->vote($this->assembly);
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        $open = PageState::of($this->assembly->fresh());
        app(VoteControl::class)->close($this->assembly, $vote, $this->admin);
        $closed = PageState::of($this->assembly->fresh());
        app(Confirm::class)->confirm($this->assembly, $vote->fresh(), $this->admin);

        $this->assertNotSame($open, $closed);
        $this->assertNotSame($closed, PageState::of($this->assembly->fresh()));
    }

    public function test_results_still_show_after_the_assembly_ended(): void
    {
        $this->closedQuestion(1, true);
        $this->assembly->forceFill(['status' => Assembly::ENDED])->save();

        $this->page($this->voter($this->assembly))->assertOk()->assertSee('Budget question 1 (invented)')->assertSee('Recorded who has voted');
    }

    public function test_unopposed_result_only_after_closing(): void
    {
        $member = $this->voter($this->assembly);
        $vote = $this->unopposed($this->assembly, AssemblyVote::OPEN, null, 'Una Solo (example)');
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        $this->page($member)->assertOk()->assertDontSee('Results')->assertDontSee('is elected.');

        app(VoteControl::class)->close($this->assembly, $vote, $this->admin);

        $this->page($member)->assertSee('Results')->assertSee('Do you elect Una Solo (example) as Auditor (example)?', false)
            ->assertSee('Yes: 2, No: 0, Abstain: 0.', false)->assertSee('Una Solo (example) is elected.', false)->assertDontSee('Passed.');
    }
}
