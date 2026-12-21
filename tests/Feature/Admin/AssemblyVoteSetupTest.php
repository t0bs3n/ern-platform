<?php

namespace Tests\Feature\Admin;

use App\Assembly\VoteSetup;
use App\Assembly\VoteTopic;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-12: preparing votes (questions and elections) as drafts. Invented members only. */
class AssemblyVoteSetupTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
    }

    public function test_an_admin_adds_a_question_with_wording_and_topic(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=question')->assertOk()->assertSee('Wording')->assertSee('Topic');
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => '  Do you approve the invented budget?  ', 'topic' => 'general'])
            ->assertSessionHas('status', 'Vote saved.');
        $vote = AssemblyVote::query()->firstOrFail();
        $this->assertSame('question', $vote->kind);
        $this->assertSame('Do you approve the invented budget?', $vote->title);
        $this->assertSame('general', $vote->topic);
        $this->assertSame('simple', $vote->majority);
        $this->assertSame('draft', $vote->status);
        $this->assertSame(1, $vote->position);
        $this->assertNull($vote->places);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertOk()->assertSee('Do you approve the invented budget?');

        $second = $this->addQuestion($assembly, ['title' => 'Second invented question']);
        $this->assertSame(2, $second->position);
        $this->assertSame(0, MemberAdminLog::count());
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => '', 'topic' => 'general'])->assertSessionHasErrors('title');
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => str_repeat('a', 301), 'topic' => 'general'])->assertSessionHasErrors('title');
        $this->assertSame(2, AssemblyVote::count());
    }

    public function test_an_admin_adds_an_election_with_office_and_places(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=election')->assertOk()->assertSee('Office')->assertSee('Places to fill')
            ->assertSee('For example Board or Auditor.')->assertSee('Each voter has this many votes, at most one per candidate, and may give fewer.');
        $vote = $this->addElection($assembly, ['title' => 'Auditor (invented)', 'places' => '3']);
        $this->assertSame('election', $vote->kind);
        $this->assertSame('election', $vote->topic);
        $this->assertSame(3, (int) $vote->places);
        $this->assertSame('simple', $vote->majority);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertOk()->assertSee('Candidates')->assertSee('Add a candidate')
            ->assertSee('Only ordinary members can be elected to the board (statutes § 9).');
        $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=other')->assertNotFound();
    }

    public function test_places_outside_one_to_nine_are_refused(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        foreach (['0', '10', '-1', 'x', '', '1.5', ['2']] as $places) {
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Board (invented)', 'places' => $places])->assertSessionHasErrors('places');
        }
        $this->assertSame(0, AssemblyVote::count());
        foreach (['1', '9'] as $places) {
            $this->addElection($assembly, ['places' => $places]);
        }
        $vote = AssemblyVote::query()->first();
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Board (invented)', 'places' => '12'])->assertSessionHasErrors('places');
        $this->assertSame(1, (int) $vote->fresh()->places);
    }

    public function test_the_majority_follows_the_topic_and_cannot_be_posted(): void
    {
        $assembly = $this->assembly(Assembly::INVITED, attributes: ['names_statutes' => true, 'names_dissolution' => true, 'names_merger' => true, 'names_legal_form' => true]);
        $expected = ['general' => 'simple', 'discharge' => 'simple', 'statutes' => 'three_quarters', 'dissolution' => 'three_quarters', 'merger' => 'three_quarters', 'legal_form' => 'three_quarters',
            'expulsion' => 'simple', 'honorary' => 'simple', 'make_ordinary' => 'simple'];
        foreach ($expected as $topic => $majority) {
            $vote = $this->addQuestion($assembly, ['topic' => $topic, 'majority' => $topic === 'general' ? 'three_quarters' : 'simple']);
            $this->assertSame($majority, $vote->majority, $topic);
        }
        $vote = AssemblyVote::query()->where('topic', 'statutes')->first();
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Changed', 'topic' => 'general', 'majority' => 'three_quarters'])->assertSessionHasNoErrors();
        $this->assertSame('simple', $vote->fresh()->majority);
    }

    public function test_three_quarter_topics_are_offered_only_with_the_agenda_box(): void
    {
        $without = $this->assembly(Assembly::INVITED);
        $page = $this->actingAs($this->admin)->get($this->base($without).'/new?kind=question')->assertOk();
        $page->assertSee('value="general"', false)->assertSee('value="expulsion"', false)->assertSee('value="honorary"', false)->assertSee('value="make_ordinary"', false);
        foreach (['statutes', 'dissolution', 'merger', 'legal_form', 'election'] as $topic) {
            $page->assertDontSee('value="'.$topic.'"', false);
        }
        $page->assertDontSee('Needs three quarters of the votes cast (statutes § 15).');

        $with = $this->assembly(Assembly::INVITED, attributes: ['names_statutes' => true, 'names_merger' => true]);
        $page = $this->actingAs($this->admin)->get($this->base($with).'/new?kind=question')->assertOk();
        $page->assertSee('value="statutes"', false)->assertSee('value="merger"', false)->assertSee('Needs three quarters of the votes cast (statutes § 15).');
        $page->assertDontSee('value="dissolution"', false)->assertDontSee('value="legal_form"', false);
        $this->assertSame(['General', 'Discharge of the board', 'Change of the statutes', 'Merger or split', 'Expulsion of a member', 'Honorary membership', 'Making an extraordinary member ordinary'],
            array_map(fn (VoteTopic $topic) => $topic->label(), VoteTopic::offeredFor($with)));
    }

    public function test_a_forged_three_quarter_topic_without_the_box_is_refused(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        foreach (['statutes', 'dissolution', 'merger', 'legal_form'] as $topic) {
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => 'Forged', 'topic' => $topic])
                ->assertSessionHasErrors(['vote' => 'The agenda does not name this topic, so the assembly cannot decide on it (statutes § 13 (5)).']);
        }
        foreach (['election', 'nonsense', ''] as $topic) {
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => 'Forged', 'topic' => $topic])->assertSessionHasErrors('topic');
        }
        $this->assertSame(0, AssemblyVote::count());
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Forged', 'topic' => 'statutes'])->assertSessionHasErrors('vote');
        $this->assertSame('general', $vote->fresh()->topic);
    }

    public function test_the_change_of_purpose_line_is_shown_and_there_is_no_such_topic(): void
    {
        $assembly = $this->assembly(Assembly::INVITED, attributes: ['names_statutes' => true, 'names_dissolution' => true, 'names_merger' => true, 'names_legal_form' => true]);
        $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=question')
            ->assertSee('A change of purpose needs the consent of all members in writing (statutes § 15). The platform cannot record it.')
            ->assertDontSee('value="purpose"', false)->assertDontSee('Change of purpose');
        $this->assertNull(VoteTopic::tryFrom('purpose'));
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => 'Purpose', 'topic' => 'purpose'])->assertSessionHasErrors('topic');
    }

    public function test_votes_cannot_be_added_to_a_draft_an_ended_or_a_canceled_assembly(): void
    {
        foreach ([Assembly::DRAFT, Assembly::ENDED, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=question')->assertRedirect('/admin/assembly/'.$assembly->id)
                ->assertSessionHasErrors(['assembly' => 'Votes can be prepared only for an invited assembly or during it.']);
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => 'Late', 'topic' => 'general'])
                ->assertSessionHasErrors(['vote' => 'Votes can be prepared only for an invited assembly or during it.']);
            $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk()
                ->assertDontSee('Add a question')->assertDontSee('Add an election');
        }
        $this->assertSame(0, AssemblyVote::count());
        $invited = $this->assembly(Assembly::INVITED);
        $open = $this->assembly(Assembly::OPEN);
        foreach ([$invited, $open] as $assembly) {
            $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertSee('Add a question')->assertSee('Add an election');
        }

        // A draft vote of an assembly that ended cannot be changed any more.
        $vote = $this->addQuestion($open);
        $open->forceFill(['status' => Assembly::ENDED])->save();
        $this->actingAs($this->admin)->put($this->path($open, $vote), ['title' => 'Changed', 'topic' => 'general'])->assertSessionHasErrors(['vote' => 'Votes can be prepared only for an invited assembly or during it.']);
        $this->assertSame('Do you approve the invented budget?', $vote->fresh()->title);
    }

    public function test_expulsion_and_honorary_need_a_member_before_opening(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = $this->named('Anna', 'Example', 'extraordinary');
        foreach (['expulsion', 'honorary'] as $topic) {
            $vote = $this->addQuestion($assembly, ['topic' => $topic]);
            $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertOk()->assertSee('Member')->assertSee('Choose the member this vote is about.');
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasErrors(['vote' => 'Choose the member this vote is about.']);
            $this->assertSame('draft', $vote->fresh()->status);

            $this->actingAs($this->admin)->get($this->path($assembly, $vote).'?for=subject&q=Anna')->assertSee('Anna Example')->assertSee('Choose');
            $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $member->id])->assertSessionHasNoErrors();
            $this->assertSame($member->id, (int) $vote->fresh()->subject_user_id);
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();
            $this->assertSame('open', $vote->fresh()->status);
        }
        // A person who is not a current member cannot be chosen.
        $ended = $this->named('Eva', 'Gone');
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $unapproved = User::factory()->unapproved()->ordinary()->create();
        $leaving = $this->named('Lea', 'Leaving');
        $leaving->forceFill(['membership_end_requested_at' => now()])->save();
        $vote = $this->addQuestion($assembly, ['topic' => 'expulsion']);
        foreach ([$ended->id, $unapproved->id, $leaving->id, 999999, 'x'] as $id) {
            $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $id])->assertSessionHasErrors(['vote' => 'Choose a current member.']);
        }
        $this->assertNull($vote->fresh()->subject_user_id);
        // A general question has no member.
        $general = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->put($this->path($assembly, $general, '/subject'), ['member' => $member->id])->assertSessionHasErrors(['vote' => 'This topic does not name a member.']);
        $this->assertNull($general->fresh()->subject_user_id);
    }

    public function test_making_ordinary_accepts_only_an_extraordinary_member(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addQuestion($assembly, ['topic' => 'make_ordinary']);
        $ordinary = $this->named('Olga', 'Ordinary');
        $extra = $this->named('Emil', 'Extra', 'extraordinary');
        $unset = User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Notset']);
        foreach ([$ordinary, $unset] as $member) {
            $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $member->id])->assertSessionHasErrors(['vote' => 'Only an extraordinary member can be made ordinary.']);
        }
        $this->assertNull($vote->fresh()->subject_user_id);
        $page = $this->actingAs($this->admin)->get($this->path($assembly, $vote).'?for=subject&q=e')->assertOk();
        $page->assertSee('Emil Extra')->assertDontSee('Olga Ordinary')->assertDontSee('Nora Notset');
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $extra->id])->assertSessionHasNoErrors();
        $this->assertSame($extra->id, (int) $vote->fresh()->subject_user_id);

        // Expulsion searches among all current members.
        $expulsion = $this->addQuestion($assembly, ['topic' => 'expulsion']);
        $this->actingAs($this->admin)->get($this->path($assembly, $expulsion).'?for=subject&q=Olga')->assertSee('Olga Ordinary');
    }

    public function test_the_subject_is_left_out_by_itself_and_not_counted_in_m(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $subject = $this->voter($assembly);
        $other = $this->voter($assembly);
        $vote = $this->addQuestion($assembly, ['topic' => 'expulsion']);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Members entitled to vote now: 2.');
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $subject->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Members entitled to vote now: 1.')->assertSee($subject->full_name);
        $this->assertSame(0, AssemblyVoteExclusion::count());
        // The subject is not added as a left-out member either.
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $subject->id])->assertSessionHasErrors(['vote' => 'This member is left out already.']);
        $this->assertSame(0, AssemblyVoteExclusion::count());
        // Clearing the member brings them back.
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => ''])->assertSessionHas('status', 'The member was removed from the vote.');
        $this->assertNull($vote->fresh()->subject_user_id);
        $this->assertNotNull($other->id);
    }

    public function test_also_leave_out_adds_and_removes_a_member(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addQuestion($assembly);
        $member = $this->named('Lina', 'Leftout');
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Also leave out')->assertSee('Only when the board decided so.');
        $this->actingAs($this->admin)->get($this->path($assembly, $vote).'?for=left-out&q=Lina')->assertSee('Lina Leftout')->assertSee('Leave out');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $member->id])->assertSessionHasNoErrors();
        $this->assertSame(1, AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->where('user_id', $member->id)->count());
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Lina Leftout')->assertSee('Remove');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $member->id])->assertSessionHasErrors(['vote' => 'This member is left out already.']);
        $this->assertSame(1, AssemblyVoteExclusion::count());
        $ended = $this->named('Eva', 'Gone');
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $ended->id])->assertSessionHasErrors(['vote' => 'Choose a current member.']);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out/'.$member->id.'/remove'))->assertSessionHasNoErrors();
        $this->assertSame(0, AssemblyVoteExclusion::count());
        // An election has no left-out members.
        $election = $this->addElection($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/left-out'), ['member' => $member->id])->assertSessionHasErrors(['vote' => VoteSetup::ONLY_QUESTION]);
    }

    public function test_changing_the_topic_to_general_empties_the_member(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $member = $this->named('Emil', 'Extra', 'extraordinary');
        $vote = $this->addQuestion($assembly, ['topic' => 'make_ordinary']);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $member->id]);
        $this->assertSame($member->id, (int) $vote->fresh()->subject_user_id);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Now general', 'topic' => 'general'])->assertSessionHasNoErrors();
        $this->assertNull($vote->fresh()->subject_user_id);
        $this->assertSame('general', $vote->fresh()->topic);

        // An extraordinary member does not stay when the topic becomes one that fits only others: here all current members fit expulsion.
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Expel', 'topic' => 'expulsion']);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $member->id]);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Expel', 'topic' => 'honorary']);
        $this->assertSame($member->id, (int) $vote->fresh()->subject_user_id);
    }

    public function test_candidates_only_approved_current_ordinary_members(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly);
        $refused = [
            'extraordinary' => $this->named('Emil', 'Extra', 'extraordinary'),
            'not set' => User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Notset']),
            'unapproved' => User::factory()->unapproved()->ordinary()->create(),
            'ended' => User::factory()->ordinary()->create(['membership_ended_at' => now()]),
            'end requested' => User::factory()->ordinary()->create(['membership_end_requested_at' => now()]),
        ];
        foreach ($refused as $member) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $member->id])
                ->assertSessionHasErrors(['vote' => 'Only ordinary members can be elected to the board (statutes § 9).']);
        }
        foreach ([999999, 'x', ''] as $id) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $id])->assertSessionHasErrors('vote');
        }
        $this->assertSame(0, AssemblyCandidate::count());
        $ok = $this->named('Olga', 'Ordinary');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $ok->id])->assertSessionHasNoErrors();
        $this->assertSame(1, AssemblyCandidate::count());

        $page = $this->actingAs($this->admin)->get($this->path($assembly, $vote).'?for=candidate&q=a')->assertOk();
        $page->assertDontSee('Emil Extra')->assertDontSee('Nora Notset');
        // A question has no candidates.
        $question = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/candidates'), ['member' => $ok->id])->assertSessionHasErrors(['vote' => VoteSetup::ONLY_ELECTION]);
    }

    public function test_candidates_are_listed_by_last_name_and_the_name_is_copied(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly);
        $zeller = $this->named('Anna', 'Zeller');
        $berg = $this->named('Zoe', 'Berg');
        $meyer = $this->named('Max', 'Meyer');
        foreach ([$zeller, $berg, $meyer] as $member) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $member->id])->assertSessionHasNoErrors();
        }
        $rows = AssemblyCandidate::query()->where('vote_id', $vote->id)->orderBy('position')->get();
        $this->assertSame(['Zoe Berg', 'Max Meyer', 'Anna Zeller'], $rows->pluck('name')->all());
        $this->assertSame([1, 2, 3], $rows->pluck('position')->all());
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSeeInOrder(['Zoe Berg', 'Max Meyer', 'Anna Zeller']);

        // The name is a copy: a rename of the account does not change it.
        $berg->forceFill(['last_name' => 'Renamed'])->save();
        $this->assertSame('Zoe Berg', AssemblyCandidate::query()->where('user_id', $berg->id)->value('name'));
        $long = $this->named(str_repeat('F', 100), str_repeat('L', 100));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $long->id]);
        $this->assertSame(201, mb_strlen((string) AssemblyCandidate::query()->where('user_id', $long->id)->value('name')));
    }

    public function test_a_candidate_twice_is_refused_and_removing_renumbers(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addElection($assembly);
        $members = [$this->named('A', 'Adler'), $this->named('B', 'Bauer'), $this->named('C', 'Chen')];
        foreach ($members as $member) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $member->id]);
        }
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $members[1]->id])->assertSessionHasErrors(['vote' => 'This member is a candidate already.']);
        $this->assertSame(3, AssemblyCandidate::count());
        $middle = AssemblyCandidate::query()->where('user_id', $members[1]->id)->first();
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates/'.$middle->id.'/remove'))->assertSessionHasNoErrors();
        $this->assertSame([['Chen', 2], ['Adler', 1]], AssemblyCandidate::query()->orderByDesc('position')->get()->map(fn ($row) => [explode(' ', $row->name)[1], $row->position])->all());
        $this->assertSame([1, 2], AssemblyCandidate::query()->orderBy('position')->pluck('position')->all());
        // An unlinked row (the member left ERN) keeps its place.
        $adler = AssemblyCandidate::query()->where('user_id', $members[0]->id)->first();
        $adler->forceFill(['user_id' => null])->save();
        $late = $this->named('D', 'Aaron');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $late->id]);
        $this->assertSame(1, $adler->fresh()->position);
        $this->assertEquals(['Adler' => 1, 'Aaron' => 2, 'Chen' => 3], AssemblyCandidate::query()->get()->mapWithKeys(fn ($row) => [explode(' ', $row->name)[1] => $row->position])->all());
    }

    public function test_an_election_has_at_most_30_candidates(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly);
        foreach (range(1, 30) as $i) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => User::factory()->ordinary()->create()->id])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => User::factory()->ordinary()->create()->id])
            ->assertSessionHasErrors(['vote' => 'An election can have at most 30 candidates.']);
        $this->assertSame(30, AssemblyCandidate::count());
        $this->assertSame(range(1, 30), AssemblyCandidate::query()->orderBy('position')->pluck('position')->all());
    }

    public function test_only_a_draft_can_be_changed(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = $this->voter($assembly);
        $other = $this->named('Lina', 'Leftout');
        $question = $this->addQuestion($assembly, ['topic' => 'expulsion']);
        $this->actingAs($this->admin)->put($this->path($assembly, $question, '/subject'), ['member' => $member->id]);
        $election = $this->addElection($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/candidates'), ['member' => $member->id]);
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/candidates'), ['member' => $other->id]);
        foreach ([$question, $election] as $vote) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();
        }
        $before = [AssemblyVote::orderBy('id')->get()->toArray(), AssemblyCandidate::orderBy('id')->get()->toArray(), AssemblyVoteExclusion::count()];
        $message = 'Only a draft vote can be changed.';
        $this->actingAs($this->admin)->put($this->path($assembly, $question), ['title' => 'Changed', 'topic' => 'general'])->assertSessionHasErrors(['vote' => $message]);
        $this->actingAs($this->admin)->put($this->path($assembly, $question, '/subject'), ['member' => ''])->assertSessionHasErrors(['vote' => $message]);
        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/left-out'), ['member' => $other->id])->assertSessionHasErrors(['vote' => $message]);
        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/left-out/'.$other->id.'/remove'))->assertSessionHasErrors(['vote' => $message]);
        $this->actingAs($this->admin)->put($this->path($assembly, $election), ['title' => 'Changed', 'places' => 5])->assertSessionHasErrors(['vote' => $message]);
        $candidate = AssemblyCandidate::query()->first();
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/candidates'), ['member' => User::factory()->ordinary()->create()->id])->assertSessionHasErrors(['vote' => $message]);
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/candidates/'.$candidate->id.'/remove'))->assertSessionHasErrors(['vote' => $message]);
        $this->assertSame($before, [AssemblyVote::orderBy('id')->get()->toArray(), AssemblyCandidate::orderBy('id')->get()->toArray(), AssemblyVoteExclusion::count()]);
        // The open vote page shows no forms to change it.
        $this->actingAs($this->admin)->get($this->path($assembly, $election))->assertDontSee('Save the vote', false)->assertDontSee('Add a candidate');
    }

    public function test_a_vote_of_another_assembly_and_a_candidate_of_another_vote_answer_404(): void
    {
        $one = $this->assembly(Assembly::INVITED);
        $two = $this->assembly(Assembly::INVITED);
        $voteOfTwo = $this->addQuestion($two);
        $member = $this->named('Olga', 'Ordinary');
        $this->actingAs($this->admin)->get($this->path($one, $voteOfTwo))->assertNotFound();
        $this->actingAs($this->admin)->put($this->path($one, $voteOfTwo), ['title' => 'x', 'topic' => 'general'])->assertNotFound();
        $this->actingAs($this->admin)->put($this->path($one, $voteOfTwo, '/subject'), ['member' => $member->id])->assertNotFound();
        $this->actingAs($this->admin)->post($this->path($one, $voteOfTwo, '/open'))->assertNotFound();
        $this->actingAs($this->admin)->post($this->path($one, $voteOfTwo, '/close'))->assertNotFound();
        $this->actingAs($this->admin)->get($this->path($one, $voteOfTwo, '/cancel'))->assertNotFound();
        $this->actingAs($this->admin)->post($this->path($one, $voteOfTwo, '/cancel'))->assertNotFound();

        $election = $this->addElection($one);
        $other = $this->addElection($one, ['title' => 'Other office']);
        $this->actingAs($this->admin)->post($this->path($one, $election, '/candidates'), ['member' => $member->id]);
        $candidate = AssemblyCandidate::query()->firstOrFail();
        $this->actingAs($this->admin)->post($this->path($one, $other, '/candidates/'.$candidate->id.'/remove'))->assertNotFound();
        $this->assertSame(1, AssemblyCandidate::count());
        $this->actingAs($this->admin)->get($this->base($one).'/999999')->assertNotFound();
    }

    public function test_raw_html_in_wording_and_office_is_escaped(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $question = $this->addQuestion($assembly, ['title' => '<script>alert(1)</script> budget']);
        $election = $this->addElection($assembly, ['title' => '<b onmouseover=x>Board</b>']);
        $this->actingAs($this->admin)->get($this->path($assembly, $question))->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; budget', false);
        $this->actingAs($this->admin)->get($this->path($assembly, $election))->assertDontSee('<b onmouseover=x>', false);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b onmouseover=x>', false);
    }

    public function test_a_forged_list_where_one_value_belongs_gives_an_error_not_a_crash(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => ['x'], 'topic' => ['general']])->assertSessionHasErrors(['title', 'topic']);
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => ['1']])->assertSessionHasErrors('vote');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => ['1']])->assertSessionHasErrors('vote');
        $this->actingAs($this->admin)->get($this->path($assembly, $vote).'?q[]=a&for[]=subject')->assertOk();
    }

    public function test_question_form_refuses_topic_election(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);

        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'question', 'title' => 'Sneaky', 'topic' => 'election'])->assertSessionHasErrors('topic');
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['kind' => 'question', 'title' => 'Sneaky', 'topic' => 'election'])->assertSessionHasErrors('topic');

        $this->assertSame('general', $vote->fresh()->topic);
        $this->assertSame(0, AssemblyVote::query()->where('topic', 'election')->count());
    }

    public function test_single_candidate_must_be_current_ordinary_when_added(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly, ['places' => 1]);

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Emil', 'Extra', 'extraordinary')->id])->assertSessionHasErrors('vote');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => User::factory()->ordinary()->create(['membership_ended_at' => now()])->id])->assertSessionHasErrors('vote');
        $this->assertSame(0, AssemblyCandidate::count());
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Olga', 'Ordinary')->id])->assertSessionHasNoErrors();
        $this->assertSame(1, AssemblyCandidate::count());
    }
}
