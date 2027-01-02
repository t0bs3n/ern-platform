<?php

namespace Tests\Feature\Admin;

use App\Assembly\VoteSetup;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/** R8-37: what an election is for in the board election of two steps (`board_part`), and the warning on a chair election. Invented people only. */
class AssemblyBoardPartTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private const NO_WHOLE = 'No election of the whole board of this assembly is confirmed yet. The 1st and the 2nd Chair are elected from those elected to the board.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
    }

    private function warning(array $names): string
    {
        return 'Not elected to the board in this assembly: '.implode(', ', $names).'. A chair must be one of those elected to the board, or "Update the board list" refuses the result.';
    }

    /** A confirmed election of the whole board with the given people elected. */
    private function confirmedWhole(Assembly $assembly, array $elected, string $part = 'whole'): AssemblyVote
    {
        $vote = $this->vote($assembly, AssemblyVote::CONFIRMED, [
            'kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'title' => 'Board (invented)', 'places' => 3, 'board_part' => $part, 'position' => 9,
        ]);
        foreach ($elected as $i => $member) {
            $this->candidate($vote, $member, $member->full_name, $i + 1)->forceFill(['votes' => 5, 'rank' => $i + 1, 'outcome' => AssemblyCandidate::ELECTED])->save();
        }

        return $vote;
    }

    public function test_an_election_saves_what_it_is_for(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $this->actingAs($this->admin)->get($this->base($assembly).'/new?kind=election')->assertOk()
            ->assertSee('For the board')->assertSee('Not for the board')->assertSee('The whole board')->assertSee('1st Chair')->assertSee('2nd Chair')
            ->assertSee('Used by "Update the board list" after the assembly.');

        $whole = $this->addElection($assembly, ['title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole']);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair2']);
        $none = $this->addElection($assembly, ['title' => 'Auditor (invented)', 'places' => 1]);

        $this->assertSame(['whole', 'chair2', null], [$whole->board_part, $chair->board_part, $none->board_part]);

        $this->actingAs($this->admin)->put($this->path($assembly, $chair), ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1'])->assertSessionHasNoErrors();
        $this->assertSame('chair1', $chair->fresh()->board_part);
        $this->actingAs($this->admin)->put($this->path($assembly, $chair), ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => ''])->assertSessionHasNoErrors();
        $this->assertNull($chair->fresh()->board_part);
        $this->actingAs($this->admin)->get($this->path($assembly, $whole))->assertOk()->assertSee('value="whole" selected', false);
    }

    public function test_a_question_never_stores_it(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);

        $question = $this->addQuestion($assembly, ['board_part' => 'whole']);

        $this->assertNull($question->board_part);
        $this->actingAs($this->admin)->put($this->path($assembly, $question), ['title' => 'Do you approve the invented budget?', 'topic' => 'general', 'board_part' => 'chair1'])->assertSessionHasNoErrors();
        $this->assertNull($question->fresh()->board_part);
        $this->actingAs($this->admin)->get($this->path($assembly, $question))->assertOk()->assertDontSee('name="board_part"', false);
    }

    public function test_an_unknown_answer_is_refused(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly, ['places' => 1, 'board_part' => 'chair1']);

        foreach (['bogus', 'deputies', 'Whole', ['whole']] as $value) {
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Board (invented)', 'places' => 3, 'board_part' => $value])
                ->assertSessionHasErrors(['board_part' => 'Choose one of the offered answers.']);
            $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Board (invented)', 'places' => 1, 'board_part' => $value])
                ->assertSessionHasErrors(['board_part' => 'Choose one of the offered answers.']);
        }
        $this->assertSame(1, AssemblyVote::count());
        $this->assertSame('chair1', $vote->fresh()->board_part);
    }

    public function test_a_chair_election_fills_one_place_and_the_whole_board_at_least_two(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);

        foreach (['chair1', 'chair2'] as $part) {
            $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Chair (invented)', 'places' => 2, 'board_part' => $part])
                ->assertSessionHasErrors(['vote' => 'An election for 1st Chair or 2nd Chair fills one place.']);
        }
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Board (invented)', 'places' => 1, 'board_part' => 'whole'])
            ->assertSessionHasErrors(['vote' => 'An election of the whole board fills at least two places.']);
        $this->assertSame(0, AssemblyVote::count());

        $vote = $this->addElection($assembly, ['places' => 1, 'board_part' => 'chair1']);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Chair (invented)', 'places' => 2, 'board_part' => 'chair1'])
            ->assertSessionHasErrors(['vote' => 'An election for 1st Chair or 2nd Chair fills one place.']);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'whole'])
            ->assertSessionHasErrors(['vote' => 'An election of the whole board fills at least two places.']);
        $this->assertSame([1, 'chair1'], [(int) $vote->fresh()->places, $vote->fresh()->board_part]);
    }

    public function test_it_cannot_be_changed_after_the_draft(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        foreach ([AssemblyVote::OPEN, AssemblyVote::CLOSED, AssemblyVote::CONFIRMED] as $i => $status) {
            $vote = $this->vote($assembly, $status, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 3, 'board_part' => 'whole', 'position' => $i + 1]);

            $this->actingAs($this->admin)->put($this->path($assembly, $vote), ['title' => 'Board (invented)', 'places' => 1, 'board_part' => 'chair1'])
                ->assertSessionHasErrors(['vote' => 'Only a draft vote can be changed.']);
            $this->assertSame('whole', $vote->fresh()->board_part);
        }
    }

    public function test_opening_an_unopposed_election_keeps_it(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        $this->candidate($vote, $this->named('Anna', 'Alder'), 'Anna Alder');

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertTrue($vote->isUnopposed());
        $this->assertSame('chair1', $vote->board_part);
    }

    public function test_the_same_member_can_be_a_candidate_in_the_whole_board_and_a_chair_election(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $anna = $this->named('Anna', 'Alder');
        $whole = $this->addElection($assembly, ['title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole']);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);

        foreach ([$whole, $chair] as $vote) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $anna->id])->assertSessionHasNoErrors();
        }

        $this->assertSame(2, AssemblyCandidate::where('user_id', $anna->id)->count());
    }

    public function test_a_chair_draft_warns_about_a_candidate_not_elected_to_the_board(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $anna = $this->named('Anna', 'Alder');
        $dan = $this->named('Dan', 'Dorn');
        $this->confirmedWhole($assembly, [$anna, $this->named('Ben', 'Birke')]);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        $this->candidate($chair, $anna, $anna->full_name, 1);
        $this->candidate($chair, $dan, $dan->full_name, 2);

        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()
            ->assertSee($this->warning(['Dan Dorn']), false)->assertDontSee(self::NO_WHOLE);
    }

    public function test_a_chair_draft_without_a_confirmed_whole_board_says_so(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair2']);
        $this->candidate($chair, $this->named('Anna', 'Alder'), 'Anna Alder');

        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()->assertSee(self::NO_WHOLE)->assertDontSee('Not elected to the board in this assembly');
    }

    public function test_no_warning_when_every_candidate_is_elected_to_the_board(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $anna = $this->named('Anna', 'Alder');
        $this->confirmedWhole($assembly, [$anna, $this->named('Ben', 'Birke')]);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        $this->candidate($chair, $anna, $anna->full_name, 1);

        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()
            ->assertDontSee('Not elected to the board in this assembly')->assertDontSee(self::NO_WHOLE);
    }

    public function test_the_warning_ignores_unconfirmed_whole_boards_and_other_assemblies(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $anna = $this->named('Anna', 'Alder');
        $other = $this->assembly(Assembly::ENDED, '2026-03-12 18:00');
        $this->confirmedWhole($other, [$anna, $this->named('Ben', 'Birke')]);
        $draft = $this->vote($assembly, AssemblyVote::DRAFT, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 3, 'board_part' => 'whole', 'position' => 5]);
        $this->candidate($draft, $anna, $anna->full_name);
        $closed = $this->vote($assembly, AssemblyVote::CLOSED, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 3, 'board_part' => 'whole', 'position' => 6]);
        $this->candidate($closed, $anna, $anna->full_name)->forceFill(['rank' => 1, 'outcome' => AssemblyCandidate::ELECTED])->save();
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        $this->candidate($chair, $anna, $anna->full_name);

        // Only a confirmed whole-board election of this assembly counts, so there is none.
        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()->assertSee(self::NO_WHOLE);

        // A confirmed one that elected somebody else: Anna is not on the board.
        $this->confirmedWhole($assembly, [$this->named('Cora', 'Cedar'), $this->named('Eva', 'Elm')]);
        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()->assertSee($this->warning(['Anna Alder']), false)->assertDontSee(self::NO_WHOLE);
    }

    public function test_the_warning_shows_on_a_draft_chair_election_only(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $anna = $this->named('Anna', 'Alder');
        $this->confirmedWhole($assembly, [$this->named('Ben', 'Birke'), $this->named('Cora', 'Cedar')]);
        $whole = $this->addElection($assembly, ['title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole']);
        $none = $this->addElection($assembly, ['title' => 'Auditor (invented)', 'places' => 1]);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        foreach ([$whole, $none, $chair] as $vote) {
            $this->candidate($vote, $anna, $anna->full_name);
        }

        foreach ([$whole, $none] as $vote) {
            $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertOk()->assertDontSee('Not elected to the board in this assembly');
        }
        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()->assertSee('Not elected to the board in this assembly');
        $chair->forceFill(['status' => AssemblyVote::OPEN])->save();
        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()->assertDontSee('Not elected to the board in this assembly');
    }

    public function test_names_in_the_warning_are_escaped(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $evil = User::factory()->ordinary()->create(['first_name' => '<b>Zed</b>', 'last_name' => 'Zorn']);
        $this->confirmedWhole($assembly, [$this->named('Ben', 'Birke'), $this->named('Cora', 'Cedar')]);
        $chair = $this->addElection($assembly, ['title' => 'Chair (invented)', 'places' => 1, 'board_part' => 'chair1']);
        $this->candidate($chair, $evil, $evil->full_name);

        $this->actingAs($this->admin)->get($this->path($assembly, $chair))->assertOk()
            ->assertSee('&lt;b&gt;Zed&lt;/b&gt; Zorn', false)->assertDontSee('<b>Zed', false);
    }

    public function test_member_and_other_roles_cannot_set_it_and_a_guest_is_sent_to_sign_in(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $vote = $this->addElection($assembly, ['title' => 'Board (invented)', 'places' => 3]);
        $before = json_encode(AssemblyVote::orderBy('id')->get()->toArray());

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $client = $this->actingAs(User::factory()->withRoles(...$roles)->create());
            $client->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole'])->assertForbidden();
            $client->put($this->path($assembly, $vote), ['title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole'])->assertForbidden();
        }
        $this->assertSame($before, json_encode(AssemblyVote::orderBy('id')->get()->toArray()));
        $this->assertNull($vote->fresh()->board_part);

        auth()->logout();
        $this->post($this->base($assembly).'/new', ['kind' => 'election', 'title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole'])->assertRedirect('/members/sign-in');
        $this->put($this->path($assembly, $vote), ['title' => 'Board (invented)', 'places' => 3, 'board_part' => 'whole'])->assertRedirect('/members/sign-in');
        $this->assertSame($before, json_encode(AssemblyVote::orderBy('id')->get()->toArray()));
    }

    /** The form request refuses other words; the class behind it never stores them either. */
    public function test_an_unknown_part_is_never_stored(): void
    {
        $fields = new ReflectionMethod(VoteSetup::class, 'fields');
        foreach (['king', '', ['whole'], 1, null] as $part) {
            $stored = $fields->invoke(app(VoteSetup::class), $this->assembly(Assembly::INVITED), AssemblyVote::ELECTION, ['title' => 'Board (invented)', 'places' => 3, 'board_part' => $part]);
            $this->assertIsArray($stored);
            $this->assertNull($stored['board_part']);
        }
    }
}
