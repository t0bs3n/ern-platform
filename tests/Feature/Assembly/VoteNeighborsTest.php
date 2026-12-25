<?php

namespace Tests\Feature\Assembly;

use App\Assembly\ApplyMakeOrdinary;
use App\Assembly\AssemblyRecord;
use App\Assembly\Attendance;
use App\Assembly\CastBallot;
use App\Assembly\Confirm;
use App\Assembly\Eligibility;
use App\Assembly\OpenVotes;
use App\Assembly\PageState;
use App\Assembly\Tally;
use App\Assembly\VoteControl;
use App\Assembly\VoteSetup;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Admin\VoteTestHelpers;
use Tests\TestCase;

/**
 * R1-84: a step for one assembly, vote or member touches and counts nothing of another one. The neighbor is made first in every test,
 * so a rule that forgets its limit finds the wrong row. Invented members only.
 */
class VoteNeighborsTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $other;

    private Assembly $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
        $this->other = $this->assembly(Assembly::OPEN);
        $this->mine = $this->assembly(Assembly::OPEN);
    }

    private function leftOut(AssemblyVote $vote, User $member, bool $board = false): void
    {
        (new AssemblyVoteExclusion)->forceFill(['vote_id' => $vote->id, 'user_id' => $member->id, 'board' => $board])->save();
    }

    private function isLeftOut(AssemblyVote $vote, User $member): bool
    {
        return AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->where('user_id', $member->id)->exists();
    }

    public function test_leaving_takes_only_this_member_from_only_this_assembly(): void
    {
        $service = app(Attendance::class);
        $first = $this->voter($this->mine);
        $me = User::factory()->ordinary()->create();
        $elsewhere = $this->attend($this->other, $me);
        $here = $this->attend($this->mine, $me);

        $this->assertNull($service->leave($this->mine, $me, null));

        $this->assertNotNull($here->fresh()->left_at);
        $this->assertNull($elsewhere->fresh()->left_at);
        $this->assertNull(AssemblyAttendance::query()->where('user_id', $first->id)->sole()->left_at);
        // An admin's "Remove" with a row of the other assembly removes nothing.
        $service->leave($this->mine, $elsewhere, $this->admin);
        $this->assertNull($elsewhere->fresh()->left_at);
    }

    public function test_the_numbers_the_list_and_the_page_state_belong_to_one_assembly(): void
    {
        $service = app(Attendance::class);
        $this->voter($this->mine);
        $counts = $service->counts($this->mine);
        $state = PageState::of($this->mine);
        $this->assertSame([1, 0], [$counts['present'], $counts['left']]);

        $foreign = $this->voter($this->other, ['first_name' => 'Foreign', 'last_name' => 'Neighbor']);
        $this->assertSame($counts, $service->counts($this->mine));
        $this->assertSame($state, PageState::of($this->mine));
        // Not on this list, so the search still offers the person.
        $page = $this->actingAs($this->admin)->get('/admin/assembly/'.$this->mine->id.'/attendance')->assertOk();
        $page->assertDontSee('Foreign Neighbor');
        $this->assertCount(1, $page->viewData('rows'));
        $hits = $this->get('/admin/assembly/'.$this->mine->id.'/attendance?q=Neighbor')->viewData('hits');
        $this->assertSame([$foreign->id], $hits->pluck('id')->all());

        $service->leave($this->other, $foreign, null);
        $this->vote($this->other, AssemblyVote::OPEN);
        $this->assertSame($counts, $service->counts($this->mine));
        $this->assertSame($state, PageState::of($this->mine));
    }

    public function test_the_record_and_the_member_page_show_only_this_assembly(): void
    {
        $me = User::factory()->ordinary()->create();
        $this->attend($this->other, $me);
        $this->voter($this->other);
        $this->voter($this->mine);
        $this->vote($this->other, AssemblyVote::CONFIRMED, ['title' => 'Foreign question']);
        $this->vote($this->other, AssemblyVote::CLOSED, ['title' => 'Foreign question']);
        $this->vote($this->other, AssemblyVote::OPEN, ['title' => 'Foreign question']);

        $record = AssemblyRecord::of($this->mine);
        $this->assertSame([1, 0, 0], [$record['counts']['total'], $record['votes']->count(), $record['unconfirmed']]);
        $this->assertSame([], OpenVotes::forMember($this->mine, $me));
        // Present elsewhere, and somebody else is present here: I am not.
        $page = $this->actingAs($me)->get('/members/assemblies/'.$this->mine->id)->assertOk()->assertDontSee('Foreign question');
        $this->assertNull($page->viewData('mine'));
    }

    public function test_every_step_refuses_a_vote_of_another_assembly(): void
    {
        $draft = $this->vote($this->other, AssemblyVote::DRAFT);
        $open = $this->vote($this->other, AssemblyVote::OPEN);
        $closed = $this->vote($this->other, AssemblyVote::CLOSED);
        $election = $this->vote($this->other, AssemblyVote::CONFIRMED, ['kind' => AssemblyVote::ELECTION]);
        $elected = $this->candidate($election);
        $elected->forceFill(['outcome' => 'elected'])->save();
        $rows = fn (): array => AssemblyVote::query()->orderBy('id')->get()->toArray();
        $before = $rows();

        $this->assertSame(VoteSetup::GONE, app(VoteControl::class)->open($this->mine, $draft, $this->admin));
        $this->assertSame(VoteSetup::GONE, app(VoteControl::class)->close($this->mine, $open, $this->admin));
        $this->assertSame(VoteSetup::GONE, app(Confirm::class)->confirm($this->mine, $closed, $this->admin));
        $this->assertSame(VoteSetup::GONE, app(Confirm::class)->accept($this->mine, $election, $elected, true, $this->admin));
        $this->assertSame(VoteSetup::GONE, app(VoteSetup::class)->setSubject($this->mine, $draft, null));
        $this->assertSame(VoteSetup::GONE, app(ApplyMakeOrdinary::class)->apply($this->mine, $election, $this->admin));

        $this->assertSame($before, $rows());
        // And a candidate of another vote is not accepted in this one.
        $mine = $this->vote($this->mine, AssemblyVote::CONFIRMED, ['kind' => AssemblyVote::ELECTION, 'present_count' => 1, 'ballots_count' => 1, 'empty_count' => 0]);
        $this->assertSame(Confirm::ONLY_ELECTED, app(Confirm::class)->accept($this->mine, $mine, $elected, true, $this->admin));
        $this->assertNull($elected->fresh()->accepted_at);
    }

    public function test_the_draft_of_a_vote_changes_nothing_in_another_draft(): void
    {
        $setup = app(VoteSetup::class);
        $this->vote($this->other, AssemblyVote::DRAFT, ['position' => 7]);
        $new = $setup->create($this->mine, AssemblyVote::QUESTION, ['title' => 'First question', 'topic' => 'general']);
        $this->assertSame(1, (int) $new->position);

        $member = $this->named('Alex', 'Example', 'extraordinary');
        $second = $this->named('Robin', 'Example');
        $values = ['topic' => 'make_ordinary'];
        $foreign = $this->vote($this->mine, AssemblyVote::DRAFT, $values);
        $draft = $this->vote($this->mine, AssemblyVote::DRAFT, $values);
        $this->leftOut($foreign, $member);
        $this->leftOut($foreign, $second);
        $this->leftOut($draft, $second);

        // Left out in the other vote does not count as left out here.
        $this->assertNull($setup->leaveOut($this->mine, $draft, $member->id));
        $this->assertNull($setup->setSubject($this->mine, $draft, $member->id));
        $this->assertFalse($this->isLeftOut($draft, $member));
        $this->assertTrue($this->isLeftOut($draft, $second) && $this->isLeftOut($foreign, $member));

        $this->assertNull($setup->setSubject($this->mine, $draft, null));
        $this->assertNull($setup->leaveOut($this->mine, $draft, $member->id));
        $this->assertNull($setup->takeBack($this->mine, $draft, $second->id));
        $this->assertFalse($this->isLeftOut($draft, $second));
        $this->assertTrue($this->isLeftOut($draft, $member) && $this->isLeftOut($foreign, $second));
    }

    public function test_candidates_of_another_election_are_neither_counted_nor_removed(): void
    {
        $setup = app(VoteSetup::class);
        $kind = ['kind' => AssemblyVote::ELECTION];
        $foreign = $this->vote($this->mine, AssemblyVote::DRAFT, $kind);
        for ($i = 1; $i <= VoteSetup::MAX_CANDIDATES; $i++) {
            $kept = $this->candidate($foreign, null, 'Candidate '.$i.' (example)', $i);
        }
        $draft = $this->vote($this->mine, AssemblyVote::DRAFT, $kind);

        $this->assertNull($setup->addCandidate($this->mine, $draft, $this->named('Alex', 'Example')->id));
        $setup->removeCandidate($this->mine, $draft, $kept->id);
        $this->assertNotNull($kept->fresh());

        // One candidate for one place is held as a question, whatever stands in the other election.
        $draft->forceFill(['places' => 1])->save();
        $this->voter($this->mine);
        $this->assertNull(app(VoteControl::class)->open($this->mine, $draft, $this->admin));
        $this->assertSame(AssemblyVote::QUESTION, $draft->fresh()->kind);

        // An election without a candidate of its own does not open.
        $empty = $this->vote($this->mine, AssemblyVote::DRAFT, $kind);
        $this->assertSame(VoteControl::NO_CANDIDATES, app(VoteControl::class)->open($this->mine, $empty, $this->admin));
    }

    public function test_who_is_left_out_of_another_vote_may_vote_here_and_is_offered_here(): void
    {
        $me = $this->voter($this->mine, ['first_name' => 'Alex', 'last_name' => 'Neighbor']);
        $foreign = $this->vote($this->mine, AssemblyVote::OPEN);
        $vote = $this->vote($this->mine, AssemblyVote::OPEN);
        $this->leftOut($foreign, $me);

        $this->assertSame([$me->id], app(Eligibility::class)->entitled($vote)->pluck('id')->all());
        $this->assertNull(app(Eligibility::class)->check($me, $vote));

        $draft = $this->vote($this->mine, AssemblyVote::DRAFT);
        $page = $this->actingAs($this->admin)->get($this->path($this->mine, $draft).'?for=left-out&q=Neighbor')->assertOk();
        $this->assertSame([], $page->viewData('leftOut')->all());
        $this->assertSame([$me->id], $page->viewData('hits')->pluck('id')->all());
    }

    public function test_a_refused_ballot_ticks_only_candidates_of_this_election_again(): void
    {
        $me = $this->voter($this->mine);
        $strange = $this->candidate($this->vote($this->mine, AssemblyVote::CLOSED, ['kind' => AssemblyVote::ELECTION]));
        $vote = $this->vote($this->mine, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1]);
        $own = $this->candidate($vote);

        $page = $this->actingAs($me)->post('/members/assemblies/'.$this->mine->id.'/votes/'.$vote->id.'/ballot', ['ballot_end' => 'end', 'ballot_candidates' => [(string) $strange->id, (string) $own->id]]);
        $page->assertStatus(422);
        $this->assertSame([$own->id], $page->viewData('typed')[$vote->id]);
    }

    public function test_the_page_of_a_discharge_names_only_who_was_left_out_of_this_vote(): void
    {
        $values = ['topic' => 'discharge'];
        $foreign = $this->vote($this->mine, AssemblyVote::OPEN, $values);
        $vote = $this->vote($this->mine, AssemblyVote::OPEN, $values);
        $this->leftOut($foreign, $this->named('Foreign', 'Board'), true);
        $this->leftOut($vote, $this->named('Own', 'Board'), true);

        $this->assertSame(['Own Board'], $this->actingAs($this->admin)->get($this->path($this->mine, $vote))->assertOk()->viewData('boardOut'));
    }

    public function test_an_election_is_counted_and_confirmed_with_its_own_candidates(): void
    {
        $kind = ['kind' => AssemblyVote::ELECTION, 'places' => 1];
        $foreign = $this->vote($this->mine, AssemblyVote::CLOSED, $kind);
        $strange = $this->candidate($foreign, null, 'Foreign candidate (example)');
        $strange->forceFill(['votes' => 5, 'outcome' => 'elected'])->save();
        $vote = $this->vote($this->mine, AssemblyVote::OPEN, $kind);
        $a = $this->candidate($vote, null, 'Candidate A (example)');
        $this->candidate($vote, null, 'Candidate B (example)', 2);
        $this->assertNull(app(CastBallot::class)->election($this->voter($this->mine), $vote, [(string) $a->id]));

        $this->assertArrayNotHasKey($strange->id, app(Tally::class)->forVote($vote)['votes']);
        $this->assertNull(app(VoteControl::class)->close($this->mine, $vote, $this->admin));
        $this->assertNull(app(Confirm::class)->confirm($this->mine, $vote, $this->admin));
        $this->assertSame([5, 'elected'], [(int) $strange->fresh()->votes, $strange->fresh()->outcome]);
    }

    public function test_an_unopposed_candidate_gets_the_result_of_the_own_vote_only(): void
    {
        $foreign = $this->unopposed($this->mine, AssemblyVote::CLOSED);
        $strange = $foreign->candidates()->sole();
        $strange->forceFill(['votes' => 5, 'outcome' => 'elected'])->save();
        $before = $strange->fresh()->toArray();
        $vote = $this->unopposed($this->mine, AssemblyVote::OPEN);
        $this->assertNull(app(CastBallot::class)->question($this->voter($this->mine), $vote, 'yes'));

        $this->assertNull(app(VoteControl::class)->close($this->mine, $vote, $this->admin));
        $this->assertSame(1, (int) $vote->candidates()->sole()->votes);
        $this->assertSame($before, $strange->fresh()->toArray());
        $this->assertNull(app(Confirm::class)->confirm($this->mine, $vote, $this->admin));
    }

    public function test_the_member_page_dates_the_ordinary_membership_by_the_own_vote_and_the_own_log(): void
    {
        $kind = ['topic' => 'make_ordinary', 'applied_at' => now()->subHour()];
        $me = User::factory()->ordinary()->create();
        $neighbor = User::factory()->ordinary()->create();
        $this->vote($this->other, AssemblyVote::CONFIRMED, ['subject_user_id' => $neighbor->id] + $kind);
        $this->assertNull(ApplyMakeOrdinary::since($me));

        $this->vote($this->mine, AssemblyVote::CONFIRMED, ['subject_user_id' => $me->id] + $kind);
        MemberAdminLog::write(MemberAdminLog::KIND_SET, $this->admin->id, $neighbor->id, null, 'ordinary');
        $this->assertNotNull(ApplyMakeOrdinary::since($me));
        MemberAdminLog::write(MemberAdminLog::KIND_SET, $this->admin->id, $me->id, null, 'ordinary');
        $this->assertNull(ApplyMakeOrdinary::since($me));
    }

    public function test_a_download_of_my_data_lists_only_the_assemblies_i_attended(): void
    {
        $me = $this->voter($this->mine);
        $this->voter($this->other);

        $data = $this->actingAs($me)->withSession(['auth.password_confirmed_at' => now()->unix()])->get(route('members.profile.data'))->assertOk();
        $this->assertCount(1, json_decode((string) $data->getContent(), true)['assemblies_attended']);
    }
}
