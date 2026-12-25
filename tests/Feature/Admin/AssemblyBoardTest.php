<?php

namespace Tests\Feature\Admin;

use App\Assembly\BoardPlan;
use App\Assembly\BoardUpdate;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\ContentLog;
use App\Models\MemberAdminLog;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R8-20: "Update the board list" after an election. Invented people only; the assembly was on 12 March 2027, "today" is 13 March 2027. */
class AssemblyBoardTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-03-13 10:00:00', 'UTC'));
        $this->setUpAdmin();
        $this->assembly = $this->assembly(Assembly::ENDED);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fresh(): self
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);
    }

    private function address(?Assembly $assembly = null): string
    {
        return '/admin/assembly/'.($assembly ?? $this->assembly)->id.'/board';
    }

    /** @param  array<int, string>  $use */
    private function preview(array $use, ?Assembly $assembly = null): TestResponse
    {
        return $this->fresh()->get($this->address($assembly).'?'.http_build_query(['use' => $use]));
    }

    /** @param  array<int, string>  $use */
    private function applyUse(array $use, ?Assembly $assembly = null): TestResponse
    {
        $page = $this->preview($use, $assembly)->assertOk();
        $this->assertSame(1, preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $page->getContent(), $m), 'The preview holds a button.');

        return $this->fresh()->post($this->address($assembly), ['use' => $use, 'fingerprint' => $m[1]]);
    }

    /**
     * A confirmed election. Rows: [user|null, rank|null, outcome, accepted, name|null].
     *
     * @param  list<array{0: ?User, 1: ?int, 2: string, 3?: bool, 4?: ?string}>  $rows
     */
    private function confirmed(string $title, int $places, array $rows, int $position = 1, ?Assembly $assembly = null): AssemblyVote
    {
        $vote = $this->vote($assembly ?? $this->assembly, AssemblyVote::CONFIRMED, [
            'kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'title' => $title, 'places' => $places, 'position' => $position,
            'present_count' => 10, 'ballots_count' => 10, 'empty_count' => 0, 'confirmed_at' => now(),
        ]);
        foreach ($rows as $i => $row) {
            $candidate = $this->candidate($vote, $row[0], $row[4] ?? ($row[0]?->full_name ?? 'Anonymized Person'), $i + 1);
            $candidate->forceFill([
                'votes' => 10 - ($row[1] ?? 9), 'rank' => $row[1], 'outcome' => $row[2],
                'accepted_at' => ($row[3] ?? true) ? now() : null,
            ])->save();
        }

        return $vote;
    }

    private function elected(User $user, int $rank, bool $accepted = true): array
    {
        return [$user, $rank, AssemblyCandidate::ELECTED, $accepted];
    }

    /** @return array<string, User> */
    private function people(): array
    {
        $people = [];
        foreach (['anna' => ['Anna', 'Alder'], 'ben' => ['Ben', 'Birke'], 'cora' => ['Cora', 'Cedar'], 'dan' => ['Dan', 'Dorn'], 'eva' => ['Eva', 'Elm']] as $key => [$first, $last]) {
            $people[$key] = $this->named($first, $last);
        }

        return $people;
    }

    /** @var array<string, AssemblyVote> */
    private array $parts = [];

    /**
     * The three elections of the board in two steps: the whole board (Anna 1, Ben 2, Cora 3 unless `$whole` says otherwise), then the
     * 1st Chair (Anna) and the 2nd Chair (Ben). Returns the answers of the board form: vote id => part.
     *
     * @param  list<array<int, mixed>>|null  $whole
     * @return array<int, string>
     */
    private function boardSet(array $p, ?array $whole = null, ?User $chair1 = null, ?User $chair2 = null, int $base = 1, ?Assembly $assembly = null, string $title = 'Board election (invented)'): array
    {
        $whole ??= [$this->elected($p['cora'], 3), $this->elected($p['anna'], 1), $this->elected($p['ben'], 2)];
        $this->parts = [
            'whole' => $this->confirmed($title, max(2, count($whole)), $whole, $base, $assembly),
            'chair1' => $this->confirmed('1st Chair (invented)', 1, [$this->elected($chair1 ?? $p['anna'], 1)], $base + 1, $assembly),
            'chair2' => $this->confirmed('2nd Chair (invented)', 1, [$this->elected($chair2 ?? $p['ben'], 1)], $base + 2, $assembly),
        ];
        $use = [];
        foreach ($this->parts as $part => $vote) {
            $vote->forceFill(['board_part' => $part])->save();
            $use[$vote->id] = $part;
        }

        return $use;
    }

    private function entry(string $name, ?User $user = null, ?string $from = '2024-03-01', ?string $until = null, string $role = 'Board Member', int $position = 9, string $group = 'board'): TeamMember
    {
        $entry = (new TeamMember)->forceFill([
            'group' => $group, 'name' => $name, 'role_title' => $role, 'position' => $position, 'affiliation' => $user === null ? 'Example Institute (example)' : null,
            'user_id' => $user?->id, 'term_from' => $from, 'term_until' => $until,
        ]);
        $entry->save();

        return $entry;
    }

    private function state(): string
    {
        return json_encode([
            TeamMember::orderBy('id')->get()->toArray(), AssemblyVote::orderBy('id')->get(['id', 'applied_at', 'applied_by'])->toArray(),
            ContentLog::count(), MemberAdminLog::count(), DB::table('user_roles')->count(),
        ]);
    }

    /** The GET preview and the POST both refuse with the sentence and write nothing. */
    private function assertRefused(array $use, string $sentence): void
    {
        $before = $this->state();
        $this->preview($use)->assertOk()->assertSee(e($sentence), false)->assertDontSee('Update the board list</button>', false);
        $this->fresh()->post($this->address(), ['use' => $use, 'fingerprint' => str_repeat('a', 64)])
            ->assertRedirect()->assertSessionHasErrors(['board' => $sentence]);
        $this->assertSame($before, $this->state());
    }

    public function test_page_lists_confirmed_elections_only(): void
    {
        $p = $this->people();
        $this->confirmed('Board election (invented)', 3, [$this->elected($p['anna'], 1)]);
        $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['title' => 'A confirmed question (invented)', 'position' => 2]);
        $this->vote($this->assembly, AssemblyVote::CLOSED, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'title' => 'A closed election (invented)', 'places' => 2, 'position' => 3]);
        $other = $this->assembly(Assembly::ENDED, '2026-03-12 18:00');
        $this->confirmed('Election of another assembly (invented)', 2, [], 1, $other);

        $this->fresh()->get($this->address())->assertOk()
            ->assertSee('Update the board list')->assertSee('Choose the elections that form the board: the election of the whole board, then the elections of the 1st and the 2nd Chair from those elected. The others become deputies in the order of their votes in the first election.')
            ->assertSee('Board election (invented) (Places to fill: 3)')->assertSee('Not for the board')->assertSee('The whole board')
            ->assertSee('1st Chair')->assertSee('2nd Chair')->assertDontSee('Deputies')->assertSee('Show the preview')
            ->assertDontSee('A confirmed question (invented)')->assertDontSee('A closed election (invented)')->assertDontSee('Election of another assembly');
    }

    public function test_not_ended_assembly_shows_sentence_and_no_form(): void
    {
        $open = $this->assembly(Assembly::OPEN, '2027-04-12 18:00');
        $this->confirmed('Board election (invented)', 3, [], 1, $open);

        $this->fresh()->get($this->address($open))->assertOk()
            ->assertSee('The board list can be updated after the assembly has ended.')->assertDontSee('Show the preview')->assertDontSee('Board election (invented)');
        $this->fresh()->post($this->address($open), ['use' => [1 => 'whole'], 'fingerprint' => str_repeat('a', 64)])
            ->assertSessionHasErrors(['board' => BoardUpdate::NOT_ENDED]);
    }

    public function test_not_ended_assembly_with_a_choice_shows_the_sentence_once(): void
    {
        $open = $this->assembly(Assembly::OPEN, '2027-04-12 18:00');
        $vote = $this->confirmed('Board election (invented)', 3, [], 1, $open);
        $use = [$vote->id => 'whole'];

        $page = $this->preview($use, $open)->assertOk();
        $this->assertSame(1, substr_count($page->getContent(), BoardUpdate::NOT_ENDED));
        $page->assertDontSee('Update the board list</button>', false);

        $this->fresh()->followingRedirects()->post($this->address($open), ['use' => $use, 'fingerprint' => str_repeat('a', 64)])
            ->assertOk()->assertSee(BoardUpdate::NOT_ENDED);
        $after = $this->fresh()->get($this->address($open).'?'.http_build_query(['use' => $use]));
        $this->assertSame(1, substr_count($after->getContent(), BoardUpdate::NOT_ENDED));
    }

    public function test_no_confirmed_election_sentence(): void
    {
        $this->fresh()->get($this->address())->assertOk()->assertSee('This assembly has no confirmed election.')->assertDontSee('Show the preview');
    }

    public function test_preview_shows_order_roles_and_former(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->entry('Anna Alder', $p['anna']);
        $this->entry('Old Member (invented)', null);

        $this->preview($use)->assertOk()
            ->assertSeeInOrder(['These become the board, in this order:', '1.', 'Anna Alder (1st Chair)', 'Re-elected', 'Ben Birke (2nd Chair)', 'New', 'Cora Cedar (Deputy 1)', 'New'], false)
            ->assertSee('These move to Former board members:')->assertSee('Old Member (invented) (term ends 11 March 2027)')
            ->assertSee('New board members start on 12 March 2027.')->assertSee('Volunteers do not change. Admin rights do not change.')
            ->assertSee('Update the board list</button>', false);
    }

    public function test_preview_changes_nothing(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->entry('Anna Alder', $p['anna']);
        $before = $this->state();

        $this->preview($use)->assertOk();
        $this->assertSame($before, $this->state());
    }

    public function test_two_step_election_applies_order_and_roles(): void
    {
        $p = $this->people();
        // Ranks 1 to 5; the chairs are the first and the third: the deputies come from ranks 2, 4 and 5.
        $use = $this->boardSet($p, [
            $this->elected($p['eva'], 5), $this->elected($p['cora'], 3), $this->elected($p['anna'], 1), $this->elected($p['dan'], 4), $this->elected($p['ben'], 2),
        ], $p['anna'], $p['cora']);

        $this->applyUse($use)->assertRedirect('/admin/assembly/'.$this->assembly->id)->assertSessionHasNoErrors();

        $rows = TeamMember::where('group', 'board')->orderBy('position')->get();
        $this->assertSame(['Anna Alder', 'Cora Cedar', 'Ben Birke', 'Dan Dorn', 'Eva Elm'], $rows->pluck('name')->all());
        $this->assertSame(['1st Chair', '2nd Chair', 'Deputy 1', 'Deputy 2', 'Deputy 3'], $rows->pluck('role_title')->all());
        $this->assertSame([1, 2, 3, 4, 5], $rows->pluck('position')->all());
        // About Us shows the same order: the chair ranked third is skipped among the deputies.
        $this->get('/about')->assertOk()->assertSeeInOrder(['Anna Alder', '1st Chair', 'Cora Cedar', '2nd Chair', 'Ben Birke', 'Deputy 1', 'Dan Dorn', 'Deputy 2', 'Eva Elm', 'Deputy 3'], false);
    }

    public function test_two_elected_who_are_both_chairs_have_no_deputies(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2)]);

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame(['1st Chair', '2nd Chair'], TeamMember::where('group', 'board')->orderBy('position')->pluck('role_title')->all());
    }

    public function test_chairs_ranked_last_leave_the_deputies_by_their_own_ranks(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [
            $this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 3), $this->elected($p['dan'], 4), $this->elected($p['eva'], 5),
        ], $p['dan'], $p['eva']);

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame(['Dan Dorn', 'Eva Elm', 'Anna Alder', 'Ben Birke', 'Cora Cedar'], TeamMember::where('group', 'board')->orderBy('position')->pluck('name')->all());
    }

    public function test_reelected_keeps_entry_new_role_position_and_term_from(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $entry = $this->entry('Anna Alder', $p['anna'], '2024-03-01', null, 'Board Member', 5);

        $this->applyUse($use);

        $fresh = $entry->fresh();
        $this->assertSame('1st Chair', $fresh->role_title);
        $this->assertSame(1, $fresh->position);
        $this->assertSame('2024-03-01', $fresh->term_from->toDateString());
        $this->assertNull($fresh->term_until);
        $this->assertSame($p['anna']->id, $fresh->user_id);
        $this->assertSame(1, TeamMember::where('user_id', $p['anna']->id)->count());
    }

    public function test_reelected_name_refreshed_from_account(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $entry = $this->entry('Anna Old-Name', $p['anna']);

        $this->applyUse($use);

        $this->assertSame('Anna Alder', $entry->fresh()->name);
    }

    public function test_reelected_entry_with_a_future_end_date_gets_an_open_term(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $entry = $this->entry('Anna Alder', $p['anna'], '2024-03-01', '2027-06-30');

        $this->applyUse($use);

        $this->assertNull($entry->fresh()->term_until);
    }

    public function test_new_member_gets_linked_entry_starting_on_assembly_date(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);

        $this->applyUse($use);

        $entry = TeamMember::where('user_id', $p['ben']->id)->firstOrFail();
        $this->assertSame('board', $entry->group);
        $this->assertSame('Ben Birke', $entry->name);
        $this->assertNull($entry->affiliation);
        $this->assertSame('2027-03-12', $entry->term_from->toDateString());
        $this->assertNull($entry->term_until);
    }

    public function test_not_reelected_end_day_before_assembly_and_show_as_former(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $linked = $this->entry('Dan Dorn', $p['dan'], '2023-03-01', null, 'Board Member', 4);
        $running = $this->entry('Eva Elm', $p['eva'], '2023-03-01', '2027-06-30', 'Board Member', 5);

        $this->applyUse($use);

        $this->assertSame('2027-03-11', $linked->fresh()->term_until->toDateString());
        $this->assertSame($p['dan']->id, $linked->fresh()->user_id);
        $this->assertSame('2027-03-11', $running->fresh()->term_until->toDateString());
        $about = $this->get('/about')->assertOk();
        $this->assertSame(1, substr_count($about->getContent(), '<h1'));
        $about->assertSee('Anna Alder')->assertSee('Dan Dorn')->assertSee('Board member 2023 to 2027');
    }

    public function test_typed_unlinked_entry_becomes_former(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $typed = $this->entry('Typed Person (invented)', null, null, null);

        $this->applyUse($use);

        $this->assertSame('2027-03-11', $typed->fresh()->term_until->toDateString());
        $this->assertNull($typed->fresh()->user_id);
    }

    public function test_same_name_typed_entry_is_not_matched_and_hint_shows(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $typed = $this->entry('Anna Alder', null, '2024-03-01', null, 'Board Member', 5);

        $this->preview($use)->assertOk()
            ->assertSee('Same name as a new board member. If it is the same person, link the entry under Content first.');
        $this->applyUse($use);

        $this->assertNull($typed->fresh()->user_id);
        $this->assertSame('2027-03-11', $typed->fresh()->term_until->toDateString());
        $this->assertSame(2, TeamMember::where('name', 'Anna Alder')->count());
        $this->assertSame(1, TeamMember::where('user_id', $p['anna']->id)->count());
    }

    public function test_already_former_entries_untouched(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $old = $this->entry('Long Gone (invented)', null, '2018-01-01', '2022-12-31');
        $oldLinked = $this->entry('Anna Alder', $p['anna'], '2018-01-01', '2022-12-31');

        $this->applyUse($use);

        $this->assertSame('2022-12-31', $old->fresh()->term_until->toDateString());
        $this->assertSame('2022-12-31', $oldLinked->fresh()->term_until->toDateString());
        $this->assertSame(2, TeamMember::where('user_id', $p['anna']->id)->count());
    }

    public function test_volunteers_untouched(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $volunteer = $this->entry('Anna Alder', $p['anna'], null, null, 'Volunteer', 3, 'governance');
        $other = $this->entry('Helper (invented)', null, null, null, 'Volunteer', 4, 'governance');
        $before = [$volunteer->fresh()->toArray(), $other->fresh()->toArray()];

        $this->applyUse($use);

        $this->assertSame($before, [$volunteer->fresh()->toArray(), $other->fresh()->toArray()]);
        $this->assertSame(1, TeamMember::where('group', 'board')->where('user_id', $p['anna']->id)->count());
    }

    public function test_roles_in_user_roles_unchanged(): void
    {
        $p = $this->people();
        $editor = User::factory()->ordinary()->withRoles(Role::Editor)->create(['first_name' => 'Frida', 'last_name' => 'Fern']);
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($editor, 3)]);
        $before = json_encode(DB::table('user_roles')->orderBy('id')->get());

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame($before, json_encode(DB::table('user_roles')->orderBy('id')->get()));
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $p['anna']->id)->where('role', 'admin')->count());
    }

    public function test_all_three_votes_marked_applied(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $other = $this->confirmed('Another election (invented)', 1, [$this->elected($p['dan'], 1)], 5);

        $this->applyUse($use);

        foreach ($this->parts as $vote) {
            $this->assertNotNull($vote->fresh()->applied_at);
            $this->assertSame($this->admin->id, $vote->fresh()->applied_by);
        }
        $this->assertNull($other->fresh()->applied_at);
    }

    public function test_log_lines_ids_only(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $reelected = $this->entry('Anna Alder', $p['anna']);
        $ended = $this->entry('Dan Dorn', $p['dan']);

        $this->applyUse($use);

        $new = TeamMember::where('user_id', $p['ben']->id)->firstOrFail();
        $lines = ContentLog::orderBy('id')->get(['kind', 'action', 'item_id'])->map(fn ($l) => $l->kind.':'.$l->action.':'.$l->item_id)->all();
        $this->assertContains('person:created:'.$new->id, $lines);
        $this->assertContains('person:linked:'.$new->id, $lines);
        $this->assertContains('person:edited:'.$reelected->id, $lines);
        $this->assertContains('person:edited:'.$ended->id, $lines);
        $log = MemberAdminLog::where('action', 'board_updated')->get();
        $this->assertCount(1, $log);
        $this->assertSame('assembly:'.$this->assembly->id, $log[0]->detail);
        $this->assertNull($log[0]->member_id);
        $this->assertSame($this->admin->id, $log[0]->actor_id);
        $dump = json_encode([ContentLog::all()->toArray(), MemberAdminLog::all()->toArray()]);
        foreach (['Alder', 'Birke', 'Cedar', 'Dorn', '1st Chair'] as $word) {
            $this->assertStringNotContainsString($word, $dump);
        }
        $this->fresh()->get('/admin/system/logs/members')->assertOk()->assertSee('Updated the board list from a General Assembly');
    }

    public function test_refused_tie_at_last_place(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [
            $this->elected($p['anna'], 1), [$p['ben'], 2, AssemblyCandidate::TIE, false], [$p['cora'], 2, AssemblyCandidate::TIE, false],
        ]);

        $this->assertRefused($use, 'Board election (invented) has a tie for the last place. Hold a new election between the tied candidates first.');
    }

    public function test_refused_tie_at_the_last_place_of_a_chair_election(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->parts['chair2']->candidates()->update(['outcome' => AssemblyCandidate::TIE, 'accepted_at' => null]);

        $this->assertRefused($use, '2nd Chair (invented) has a tie for the last place. Hold a new election between the tied candidates first.');
    }

    public function test_refused_tie_among_deputies(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [
            $this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 2), $this->elected($p['dan'], 3),
        ], $p['anna'], $p['dan']);

        $this->assertRefused($use, 'Equal votes decide no order between Ben Birke and Cora Cedar. The assembly votes again first.');
    }

    public function test_tie_between_a_chair_and_a_deputy_is_accepted(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 2)]);

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame(['Anna Alder', 'Ben Birke', 'Cora Cedar'], TeamMember::where('group', 'board')->orderBy('position')->pluck('name')->all());
        $this->assertSame(['1st Chair', '2nd Chair', 'Deputy 1'], TeamMember::where('group', 'board')->orderBy('position')->pluck('role_title')->all());
    }

    public function test_tie_between_the_two_chairs_is_accepted(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 1), $this->elected($p['cora'], 2)]);

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame(['1st Chair', '2nd Chair', 'Deputy 1'], TeamMember::where('group', 'board')->orderBy('position')->pluck('role_title')->all());
    }

    public function test_refused_chair_not_elected_to_the_board(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, null, $p['dan'], $p['ben']);

        $this->assertRefused($use, 'Dan Dorn was not elected in Board election (invented). The 1st and the 2nd Chair are elected from those elected to the board.');
    }

    public function test_refused_second_chair_not_elected_to_the_board(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, null, $p['anna'], $p['eva']);

        $this->assertRefused($use, 'Eva Elm was not elected in Board election (invented). The 1st and the 2nd Chair are elected from those elected to the board.');
    }

    public function test_a_chair_is_matched_by_account_not_by_name(): void
    {
        $p = $this->people();
        // Another member with the same name as Anna, who was elected to the board, is not Anna.
        $namesake = $this->named('Anna', 'Alder');
        $use = $this->boardSet($p, null, $namesake, $p['ben']);

        $this->assertRefused($use, 'Anna Alder was not elected in Board election (invented). The 1st and the 2nd Chair are elected from those elected to the board.');
    }

    public function test_refused_same_person_as_both_chairs(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, null, $p['anna'], $p['anna']);

        $this->assertRefused($use, 'Anna Alder cannot be 1st Chair and 2nd Chair at once.');
    }

    public function test_refused_whole_board_alone_and_with_one_chair(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $whole = array_search('whole', $use, true);
        $chair1 = array_search('chair1', $use, true);
        $before = $this->state();

        foreach ([[$whole => 'whole'], [$whole => 'whole', $chair1 => 'chair1']] as $choice) {
            $this->assertRefused($choice, BoardUpdate::SHAPE);
        }
        $this->assertSame($before, $this->state());
    }

    public function test_the_old_deputies_answer_is_refused(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $deputies = $this->confirmed('Deputies (invented)', 2, [$this->elected($p['dan'], 1)], 9);
        $before = $this->state();

        $this->fresh()->get($this->address().'?'.http_build_query(['use' => $use + [$deputies->id => 'deputies']]))->assertOk()->assertSee('Choose one of the offered answers.');
        $this->fresh()->post($this->address(), ['use' => $use + [$deputies->id => 'deputies'], 'fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('board');
        $this->assertSame($before, $this->state());
    }

    public function test_board_form_preselects_what_each_election_is_for(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $other = $this->confirmed('Auditor election (invented)', 1, [$this->elected($p['dan'], 1)], 9);

        $html = $this->fresh()->get($this->address())->assertOk()->getContent();
        foreach ($use as $id => $part) {
            $this->assertSame(1, preg_match('/id="use-'.$id.'".*?<\/select>/s', $html, $m));
            $this->assertStringContainsString('value="'.$part.'" selected', $m[0]);
        }
        $this->assertSame(1, preg_match('/id="use-'.$other->id.'".*?<\/select>/s', $html, $m));
        $this->assertStringContainsString('value="none" selected', $m[0]);

        // An address with choices wins over the saved parts.
        $html = $this->fresh()->get($this->address().'?'.http_build_query(['use' => [$other->id => 'whole']]))->getContent();
        $this->assertSame(1, preg_match('/id="use-'.$other->id.'".*?<\/select>/s', $html, $m));
        $this->assertStringContainsString('value="whole" selected', $m[0]);
    }

    public function test_refused_missing_acceptance_on_a_chair_row_and_on_a_deputy_row(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->parts['chair2']->candidates()->update(['accepted_at' => null]);
        $this->assertRefused($use, 'Ben Birke has not accepted the election yet. Tick "Accepted the election" on the vote first.');

        $this->parts['chair2']->candidates()->update(['accepted_at' => now()]);
        $this->parts['whole']->candidates()->where('user_id', $p['cora']->id)->update(['accepted_at' => null]);
        $this->assertRefused($use, 'Cora Cedar has not accepted the election yet. Tick "Accepted the election" on the vote first.');
    }

    public function test_refused_chair_with_an_anonymized_account(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->parts['chair1']->candidates()->update(['user_id' => null, 'name' => 'Gone Person (invented)']);

        $this->assertRefused($use, 'The account of Gone Person (invented) no longer exists. Update the board by hand under Content.');
    }

    public function test_a_re_elected_chair_keeps_the_entry_with_the_new_role(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, null, $p['cora'], $p['anna']);
        $entry = $this->entry('Cora Cedar', $p['cora'], '2024-03-01', null, 'Board Member', 7);

        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertSame('1st Chair', $entry->fresh()->role_title);
        $this->assertSame(1, $entry->fresh()->position);
        $this->assertSame('2024-03-01', $entry->fresh()->term_from->toDateString());
        $this->assertSame(1, TeamMember::where('user_id', $p['cora']->id)->count());
    }

    public function test_refused_missing_acceptance(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2, false)]);

        $this->assertRefused($use, 'Ben Birke has not accepted the election yet. Tick "Accepted the election" on the vote first.');
    }

    public function test_refused_anonymized_account(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), [null, 2, AssemblyCandidate::ELECTED, true, 'Gone Person (invented)']]);

        $this->assertRefused($use, 'The account of Gone Person (invented) no longer exists. Update the board by hand under Content.');
    }

    public function test_refused_member_no_longer_ordinary(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $p['ben']->forceFill(['membership_kind' => 'extraordinary'])->save();

        $this->assertRefused($use, 'Ben Birke is no longer an ordinary member and cannot be on the board (statutes § 9 (2)).');
    }

    public function test_refused_end_requested(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $p['cora']->forceFill(['membership_end_requested_at' => now()])->save();

        $this->assertRefused($use, 'Cora Cedar is no longer an ordinary member and cannot be on the board (statutes § 9 (2)).');
    }

    public function test_refused_ended_membership(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $p['anna']->forceFill(['membership_ended_at' => now()])->save();

        $this->assertRefused($use, 'Anna Alder is no longer an ordinary member and cannot be on the board (statutes § 9 (2)).');
    }

    public function test_refused_wrong_shape(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        [$whole, $first, $second] = array_keys($use);
        $extra = $this->confirmed('Extra (invented)', 1, [$this->elected($p['dan'], 1)], 9);

        foreach ([
            'all not for the board' => [$whole => 'none', $first => 'none', $second => 'none'],
            'whole only' => [$whole => 'whole'],
            'chairs only' => [$first => 'chair1', $second => 'chair2'],
            'whole and one chair' => [$whole => 'whole', $first => 'chair1'],
            'whole twice' => [$whole => 'whole', $first => 'whole', $second => 'chair2'],
            'first chair twice' => [$whole => 'whole', $first => 'chair1', $second => 'chair1'],
            'three and a fourth' => $use + [$extra->id => 'chair2'],
        ] as $label => $choice) {
            $before = $this->state();
            $this->preview($choice)->assertOk()->assertSee(e(BoardUpdate::SHAPE), false);
            $this->fresh()->post($this->address(), ['use' => $choice, 'fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('board');
            $this->assertSame($before, $this->state(), $label);
        }
    }

    public function test_refused_chair_election_with_more_places(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->parts['chair1']->forceFill(['places' => 2])->save();

        $this->assertRefused($use, 'An election for 1st Chair or 2nd Chair fills one place.');
    }

    public function test_refused_board_of_one(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), [$p['ben'], null, AssemblyCandidate::NOT_ELECTED, false]]);

        $this->assertRefused($use, 'The board needs a 1st and a 2nd Chair.');
    }

    public function test_refused_nobody_elected(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [[$p['ben'], null, AssemblyCandidate::NOT_ELECTED, false]]);

        $this->assertRefused($use, 'Nobody was elected in Board election (invented).');
    }

    public function test_refused_duplicate_entries_for_one_account(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->entry('Anna Alder', $p['anna']);
        $this->entry('Anna Alder', $p['anna']);

        $this->assertRefused($use, 'Anna Alder has more than one board entry. Remove the extra one under Content first.');
    }

    public function test_refused_entry_whose_term_starts_on_the_assembly_day(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->entry('Late Starter (invented)', null, '2027-03-12');

        $this->assertRefused($use, 'Late Starter (invented) has a term that starts on or after the assembly date. Check the entry under Content first.');
    }

    public function test_refused_already_applied(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->applyUse($use)->assertSessionHasNoErrors();

        $this->assertRefused($use, 'The board list was updated from this election on 13 March 2027 already.');
    }

    public function test_refused_when_later_assembly_applied(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $later = $this->assembly(Assembly::ENDED, '2028-03-12 18:00');
        $laterVote = $this->confirmed('Later election (invented)', 2, [$this->elected($p['dan'], 1), $this->elected($p['eva'], 2)], 1, $later);
        $laterVote->forceFill(['applied_at' => now(), 'applied_by' => $this->admin->id])->save();

        $this->assertRefused($use, "A later assembly's result is on the board list already.");
    }

    public function test_refused_second_set_from_the_same_assembly(): void
    {
        $p = $this->people();
        $first = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2)]);
        $firstVotes = $this->parts;
        $second = $this->boardSet($p, [$this->elected($p['cora'], 1), $this->elected($p['dan'], 2)], $p['cora'], $p['dan'], 5);
        $this->applyUse($first)->assertSessionHasNoErrors();
        $this->assertNotNull($firstVotes['whole']->fresh()->applied_at);
        $this->assertNull($this->parts['whole']->fresh()->applied_at);

        $this->assertRefused($second, BoardUpdate::SAME_APPLIED);
    }

    public function test_the_first_apply_only_reelects_the_same_people(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2)]);
        $this->entry('Anna Alder', $p['anna']);
        $this->entry('Ben Birke', $p['ben']);

        $this->applyUse($use)->assertSessionHasNoErrors();
        $this->assertSame(2, TeamMember::where('group', 'board')->count());
    }

    public function test_an_earlier_assembly_applied_does_not_block(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $earlier = $this->assembly(Assembly::ENDED, '2026-03-12 18:00');
        $this->confirmed('Earlier election (invented)', 2, [$this->elected($p['dan'], 1), $this->elected($p['eva'], 2)], 1, $earlier)
            ->forceFill(['applied_at' => now(), 'applied_by' => $this->admin->id])->save();

        $this->applyUse($use)->assertSessionHasNoErrors();
    }

    public function test_refused_when_board_changed_since_preview(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $entry = $this->entry('Dan Dorn', $p['dan']);
        $page = $this->preview($use)->assertOk();
        preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $page->getContent(), $m);
        $entry->forceFill(['role_title' => 'Treasurer'])->save();
        $before = $this->state();

        $this->fresh()->post($this->address(), ['use' => $use, 'fingerprint' => $m[1]])
            ->assertRedirect()->assertSessionHasErrors(['board' => BoardUpdate::CHANGED]);
        $this->assertSame($before, $this->state());
    }

    public function test_refused_when_a_winner_stopped_being_ordinary_after_the_preview(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $page = $this->preview($use)->assertOk();
        $this->assertSame(1, preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $page->getContent(), $m));
        $p['ben']->forceFill(['membership_kind' => 'extraordinary'])->save();
        $before = $this->state();

        $this->fresh()->post($this->address(), ['use' => $use, 'fingerprint' => $m[1]])
            ->assertRedirect()->assertSessionHasErrors(['board' => 'Ben Birke is no longer an ordinary member and cannot be on the board (statutes § 9 (2)).']);
        $this->assertSame($before, $this->state());
    }

    public function test_term_dates_follow_the_assembly_zone_just_after_midnight(): void
    {
        $p = $this->people();
        $night = $this->assembly(Assembly::ENDED, '2027-03-12 00:30', 'Europe/Berlin');
        $use = $this->boardSet($p, null, null, null, 1, $night, 'Night election (invented)');
        $old = $this->entry('Old Member (invented)', null, '2020-01-01');

        $this->applyUse($use, $night)->assertSessionHasNoErrors();

        $this->assertSame('2027-03-12', TeamMember::where('user_id', $p['anna']->id)->firstOrFail()->term_from->toDateString());
        $this->assertSame('2027-03-11', $old->fresh()->term_until->toDateString());
    }

    public function test_refused_vote_of_other_assembly(): void
    {
        $p = $this->people();
        $other = $this->assembly(Assembly::ENDED, '2026-03-12 18:00');
        $foreign = $this->confirmed('Foreign (invented)', 2, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2)], 1, $other);

        $this->assertRefused([$foreign->id => 'whole'], 'Choose confirmed elections of this assembly.');
        $this->assertRefused([999999 => 'whole'], 'Choose confirmed elections of this assembly.');
    }

    public function test_refused_unknown_choice_value(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $before = $this->state();

        $this->fresh()->get($this->address().'?use[1]=bogus')->assertOk()->assertSee('Choose one of the offered answers.');
        $this->fresh()->get($this->address().'?use[abc]=whole')->assertOk()->assertSee('Choose one of the offered answers.');
        $this->fresh()->post($this->address(), ['use' => array_map(fn () => 'bogus', $use), 'fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('board');
        $this->fresh()->post($this->address(), ['use' => $use, 'fingerprint' => 'not-a-fingerprint'])->assertSessionHasErrors('board');
        $this->fresh()->post($this->address(), ['use' => $use])->assertSessionHasErrors('board');
        $this->assertSame($before, $this->state());
    }

    public function test_refused_unconfirmed_or_question_vote(): void
    {
        $p = $this->people();
        $closed = $this->vote($this->assembly, AssemblyVote::CLOSED, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 2, 'position' => 2]);
        $this->candidate($closed, $p['anna'])->forceFill(['rank' => 1, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();
        $question = $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['position' => 3, 'passed' => true]);

        $this->assertRefused([$closed->id => 'whole'], 'Choose confirmed elections of this assembly.');
        $this->assertRefused([$question->id => 'whole'], 'Choose confirmed elections of this assembly.');
    }

    public function test_about_us_shows_new_board_and_former_after_apply(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->entry('Dan Dorn', $p['dan'], '2023-03-01');

        $this->applyUse($use);

        $about = $this->get('/about')->assertOk();
        $this->assertSame(1, substr_count($about->getContent(), '<h1'));
        $about->assertSeeInOrder(['Anna Alder', '1st Chair', 'Ben Birke', '2nd Chair', 'Cora Cedar', 'Deputy 1'], false)
            ->assertSee('Dan Dorn, Board member 2023 to 2027');
    }

    public function test_names_escaped(): void
    {
        $p = $this->people();
        $evil = User::factory()->ordinary()->create(['first_name' => '<b>Zed</b>', 'last_name' => 'Zorn']);
        $use = $this->boardSet($p, [$this->elected($p['anna'], 1), $this->elected($evil, 2, true)], $p['anna'], $evil, 1, null, '<i>Board</i> election (invented)');
        $this->entry('<u>Typed</u> person (invented)', null);

        $this->preview($use)->assertOk()
            ->assertSee('&lt;b&gt;Zed&lt;/b&gt; Zorn (2nd Chair)', false)->assertSee('&lt;u&gt;Typed&lt;/u&gt; person', false)
            ->assertSee('&lt;i&gt;Board&lt;/i&gt; election (invented)', false)
            ->assertDontSee('<b>Zed', false)->assertDontSee('<u>Typed', false)->assertDontSee('<i>Board', false);
    }

    public function test_success_and_applied_lines_on_assembly_page(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);

        $this->fresh()->get('/admin/assembly/'.$this->assembly->id)->assertOk()->assertSee('Update the board list')
            ->assertDontSee('The board list was updated from this assembly');
        $this->applyUse($use)->assertRedirect('/admin/assembly/'.$this->assembly->id);

        $this->fresh()->get('/admin/assembly/'.$this->assembly->id)->assertOk()
            ->assertSee('About Us shows the new board. Admin rights did not change: give or remove them under Members.')
            ->assertSee('The board list was updated from this assembly on 13 March 2027.')
            ->assertDontSee('href="'.url($this->address()).'"', false);
    }

    public function test_the_link_is_not_there_before_the_assembly_has_ended_or_without_an_election(): void
    {
        $this->fresh()->get('/admin/assembly/'.$this->assembly->id)->assertOk()->assertDontSee('Update the board list');
        $open = $this->assembly(Assembly::OPEN, '2027-04-12 18:00');
        $this->confirmed('Board election (invented)', 2, [], 1, $open);
        $this->fresh()->get('/admin/assembly/'.$open->id)->assertOk()->assertDontSee('Update the board list');
    }

    /** A confirmed unopposed election (R8-31): a question with topic election and one candidate row. */
    private function solo(string $title, ?User $user, bool $passed = true, bool $accepted = true, int $position = 1, ?Assembly $assembly = null): AssemblyVote
    {
        $vote = $this->vote($assembly ?? $this->assembly, AssemblyVote::CONFIRMED, [
            'topic' => 'election', 'title' => $title, 'places' => 1, 'position' => $position, 'present_count' => 10, 'ballots_count' => 10,
            'yes_count' => $passed ? 8 : 2, 'no_count' => $passed ? 2 : 8, 'abstain_count' => 0, 'passed' => $passed, 'confirmed_at' => now(),
        ]);
        $candidate = $this->candidate($vote, $user, $user?->full_name ?? 'Anonymized Person', 1);
        $candidate->forceFill([
            'votes' => $passed ? 8 : 2, 'rank' => $passed ? 1 : null, 'outcome' => $passed ? AssemblyCandidate::ELECTED : AssemblyCandidate::NOT_ELECTED,
            'accepted_at' => $accepted && $passed ? now() : null,
        ])->save();

        return $vote;
    }

    public function test_unopposed_votes_listed_and_plain_questions_not(): void
    {
        $p = $this->people();
        $this->solo('Chair (invented)', $p['anna']);
        $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['title' => 'A plain question (invented)', 'position' => 2, 'topic' => 'general']);
        $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['title' => 'Making ordinary (invented)', 'position' => 3, 'topic' => 'make_ordinary']);

        $this->fresh()->get($this->address())->assertOk()->assertSee('Chair (invented) (Places to fill: 1)')
            ->assertDontSee('A plain question (invented)')->assertDontSee('Making ordinary (invented)');
    }

    public function test_unopposed_chair_elections_form_the_board_with_a_contested_whole_board(): void
    {
        $p = $this->people();
        $whole = $this->confirmed('Board election (invented)', 4, [
            $this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['dan'], 3), $this->elected($p['cora'], 4),
        ]);
        $first = $this->solo('1st Chair (invented)', $p['anna'], position: 2);
        $second = $this->solo('2nd Chair (invented)', $p['ben'], position: 3);

        $this->applyUse([$whole->id => 'whole', $first->id => 'chair1', $second->id => 'chair2'])->assertSessionHasNoErrors();

        $rows = TeamMember::where('group', 'board')->orderBy('position')->get();
        $this->assertSame(['Anna Alder', 'Ben Birke', 'Dan Dorn', 'Cora Cedar'], $rows->pluck('name')->all());
        $this->assertSame(['1st Chair', '2nd Chair', 'Deputy 1', 'Deputy 2'], $rows->pluck('role_title')->all());
    }

    public function test_unopposed_chair_mixed_with_contested_chair(): void
    {
        $p = $this->people();
        $whole = $this->confirmed('Board election (invented)', 3, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 3)]);
        $first = $this->solo('1st Chair (invented)', $p['anna'], position: 2);
        $second = $this->confirmed('2nd Chair (invented)', 1, [$this->elected($p['ben'], 1), [$p['cora'], 2, AssemblyCandidate::NOT_ELECTED, false]], 3);

        $this->applyUse([$whole->id => 'whole', $first->id => 'chair1', $second->id => 'chair2'])->assertSessionHasNoErrors();

        $this->assertSame(['Anna Alder', 'Ben Birke', 'Cora Cedar'], TeamMember::where('group', 'board')->orderBy('position')->pluck('name')->all());
        $this->assertNotNull($first->fresh()->applied_at);
    }

    public function test_unopposed_as_whole_board_refused(): void
    {
        $p = $this->people();
        $whole = $this->solo('Board (invented)', $p['anna']);
        $first = $this->solo('1st Chair (invented)', $p['anna'], position: 2);
        $second = $this->solo('2nd Chair (invented)', $p['ben'], position: 3);

        $this->assertRefused([$whole->id => 'whole', $first->id => 'chair1', $second->id => 'chair2'], BoardUpdate::NEEDS_TWO);
    }

    public function test_unopposed_not_passed_refused(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $this->parts['chair1']->forceFill(['kind' => AssemblyVote::QUESTION, 'passed' => false])->save();
        $this->parts['chair1']->candidates()->update(['outcome' => AssemblyCandidate::NOT_ELECTED, 'rank' => null, 'accepted_at' => null]);

        $this->assertRefused($use, 'Nobody was elected in 1st Chair (invented).');
    }

    public function test_unopposed_without_acceptance_refused(): void
    {
        $p = $this->people();
        $whole = $this->confirmed('Board election (invented)', 3, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 3)]);
        $first = $this->solo('1st Chair (invented)', $p['anna'], true, false, 2);
        $second = $this->solo('2nd Chair (invented)', $p['ben'], position: 3);

        $this->assertRefused([$whole->id => 'whole', $first->id => 'chair1', $second->id => 'chair2'], 'Anna Alder has not accepted the election yet. Tick "Accepted the election" on the vote first.');
    }

    public function test_unopposed_marked_applied_and_link_shown(): void
    {
        $p = $this->people();
        $whole = $this->confirmed('Board election (invented)', 3, [$this->elected($p['anna'], 1), $this->elected($p['ben'], 2), $this->elected($p['cora'], 3)]);
        $first = $this->solo('1st Chair (invented)', $p['anna'], position: 2);
        $second = $this->solo('2nd Chair (invented)', $p['ben'], position: 3);
        $page = '/admin/assembly/'.$this->assembly->id;
        $this->fresh()->get($page)->assertSee('Update the board list');

        $this->applyUse([$whole->id => 'whole', $first->id => 'chair1', $second->id => 'chair2'])->assertSessionHasNoErrors();

        foreach ([$whole, $first, $second] as $vote) {
            $this->assertNotNull($vote->fresh()->applied_at);
        }
        $this->fresh()->get($page)->assertSee('The board list was updated from this assembly on 13 March 2027.');
    }

    public function test_later_assembly_with_only_unopposed_applied_blocks(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $later = $this->assembly(Assembly::ENDED, '2028-03-12 18:00');
        $laterVote = $this->solo('1st Chair (invented)', $p['dan'], assembly: $later);
        $laterVote->forceFill(['applied_at' => now(), 'applied_by' => $this->admin->id])->save();

        $this->assertRefused($use, BoardUpdate::LATER_APPLIED);
    }

    public function test_same_assembly_with_an_unopposed_vote_applied_blocks_a_second_set(): void
    {
        $p = $this->people();
        $first = $this->solo('1st Chair (invented)', $p['anna']);
        $first->forceFill(['applied_at' => now(), 'applied_by' => $this->admin->id])->save();
        $use = $this->boardSet($p, [$this->elected($p['cora'], 1), $this->elected($p['dan'], 2)], $p['cora'], $p['dan'], 2);

        $this->assertRefused($use, 'The board list was updated from another election of this assembly already.');
    }

    public function test_board_help_line_updated(): void
    {
        $p = $this->people();
        $this->solo('Chair (invented)', $p['anna']);

        $this->fresh()->get($this->address())->assertOk()
            ->assertSee('A by-election or a new election after a tie is not handled here. Enter these by hand under Content.')
            ->assertDontSee('held as a question');
    }

    /** The page refuses such a choice as a whole. The class behind it leaves out what nobody offers, so it can never become an election. */
    public function test_words_that_nobody_offers_are_left_out_of_the_choice(): void
    {
        $use = $this->boardSet($this->people());
        $build = new \ReflectionMethod(BoardUpdate::class, 'build');
        $odd = [99999 => 'king', 'x' => 'whole', 88888 => ['whole'], 77777 => BoardUpdate::NONE];

        $this->assertInstanceOf(BoardPlan::class, $build->invoke(app(BoardUpdate::class), $this->assembly->fresh(), $use + $odd, false));
        $this->assertSame(BoardUpdate::SHAPE, $build->invoke(app(BoardUpdate::class), $this->assembly->fresh(), $odd, false));
        $this->preview($use + [99999 => 'king'])->assertOk()->assertDontSee('Update the board list</button>', false);
    }

    /** R1-87: a term that would end on the very day of the assembly still counts as running and ends the day before. */
    public function test_a_term_until_the_day_of_the_assembly_ends_the_day_before(): void
    {
        $p = $this->people();
        $use = $this->boardSet($p);
        $entry = $this->entry('Dan Dorn', $p['dan'], '2023-03-01', '2027-03-12', 'Board Member', 4);
        $past = $this->entry('Eva Elm', $p['eva'], '2023-03-01', '2027-03-10', 'Board Member', 5);

        $this->applyUse($use);

        $this->assertSame('2027-03-11', $entry->fresh()->term_until->toDateString());
        $this->assertSame('2027-03-10', $past->fresh()->term_until->toDateString());
    }
}
