<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesClaims;
use Tests\TestCase;

/** R4-35: the conference team checks author claims. Invented data only. */
class ConferenceClaimAdminTest extends TestCase
{
    use MakesClaims;
    use RefreshDatabase;

    private User $team;

    private ConferenceAbstract $abstract;

    protected function setUp(): void
    {
        parent::setUp();
        // A fixed day: the list prints the claim's date.
        $this->travelTo('2026-12-12 12:00:00');
        $this->conference = $this->makeConference();
        $this->abstract = $this->makeAbstract($this->conference, 'Claimed title', ['Anna Berg', 'Carl Dahl']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    private function confirm(ConferenceAbstractClaim $claim, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/confirm');
    }

    private function refuse(ConferenceAbstractClaim $claim, mixed $reason = 'We could not check it.', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/refuse', ['reason' => $reason]);
    }

    public function test_the_list_shows_open_claims_of_this_conference_only(): void
    {
        $member = $this->makeMember(['first_name' => 'Nell', 'last_name' => 'Claimant', 'institution' => 'Claim University (example)']);
        $this->makeClaim($member, $this->abstract, 1, ConferenceAbstractClaim::OPEN, 'Checked by my supervisor.');
        $other = $this->makeConference('otherconf');
        $this->makeClaim($this->makeMember(['first_name' => 'Elsewhere', 'last_name' => 'Person']), $this->makeAbstract($other, 'Foreign title'));

        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims')->assertOk()
            ->assertSee('Members say they are an author of an abstract. Check it before you confirm: the author\'s name on the abstract page then links to the member\'s researcher page. Never confirm because a name looks the same.', false)
            ->assertSee('Nell Claimant')->assertSee('Claim University (example)')->assertSee('Claimed title')
            ->assertSee('Author 2: Carl Dahl')->assertSee('Checked by my supervisor.')->assertSee('12 December 2026')
            ->assertSee('Not listed in the directory: no link shows')
            ->assertSee('Reason, shown to the member')->assertSee('Confirm')->assertSee('Refuse')
            ->assertDontSee('Foreign title')->assertDontSee('Elsewhere Person');
    }

    public function test_an_empty_list_says_so(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims')->assertOk()->assertSee('No claims waiting.');
    }

    public function test_status_filter_and_unknown_values_ignored(): void
    {
        $this->makeClaim($this->makeMember(['last_name' => 'Opened']), $this->abstract, 0, ConferenceAbstractClaim::OPEN);
        $this->makeClaim($this->makeMember(['last_name' => 'Confirmedly']), $this->abstract, 1, ConferenceAbstractClaim::CONFIRMED);
        $refusedOne = $this->makeAbstract($this->conference, 'Another', ['Q R']);
        $this->makeClaim($this->makeMember(['last_name' => 'Refusedson']), $refusedOne, 0, ConferenceAbstractClaim::REFUSED);

        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status=confirmed')->assertSee('Confirmedly')->assertDontSee('Opened')->assertDontSee('Refusedson');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status=refused')->assertSee('Refusedson')->assertSee('Not enough to go on.')->assertDontSee('Opened');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status=open')->assertSee('Opened')->assertDontSee('Confirmedly');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status=nonsense')->assertOk()->assertSee('Opened')->assertDontSee('Confirmedly');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status[]=x')->assertOk()->assertSee('Opened');
    }

    public function test_confirm_sets_the_link(): void
    {
        $member = $this->makeListedMember();
        $claim = $this->makeClaim($member, $this->abstract, 1, ConferenceAbstractClaim::OPEN, 'a note');

        $this->confirm($claim)->assertRedirect('/admin/conference/claimconf/claims')->assertSessionHas('status', 'Claim confirmed.');

        $claim->refresh();
        $this->assertSame('confirmed', $claim->status);
        $this->assertSame(1, $claim->confirmed_position);
        $this->assertNotNull($claim->decided_at);
        $this->assertNull($claim->note);
        $this->actingAs($member)->get('/conferences/claimconf/abstracts/'.$this->abstract->id)
            ->assertSee('Researcher page:')->assertSee('href="'.route('members.show', $member->slug).'"', false);
    }

    public function test_only_one_confirmed_claim_per_author_position(): void
    {
        $first = $this->makeClaim($this->makeListedMember(), $this->abstract, 0);
        $second = $this->makeClaim($this->makeListedMember('Rue', 'Fennimore'), $this->abstract, 0);

        $this->confirm($first)->assertSessionHas('status');
        $this->confirm($second)->assertSessionHasErrors(['claim' => 'Author 1 is already linked to another member. Refuse one of the two claims first.']);
        $this->assertSame('open', $second->fresh()->status);
        $this->assertSame(1, ContentLog::count());

        // The database refuses it too, whatever the code does.
        $this->expectException(UniqueConstraintViolationException::class);
        $second->forceFill(['status' => 'confirmed', 'confirmed_position' => 0])->save();
    }

    public function test_confirm_of_a_decided_claim_changes_nothing(): void
    {
        $confirmed = $this->makeClaim($this->makeMember(), $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $refused = $this->makeClaim($this->makeMember(), $this->abstract, 1, ConferenceAbstractClaim::REFUSED);
        $before = [$confirmed->fresh()->toArray(), $refused->fresh()->toArray()];

        $this->confirm($confirmed)->assertSessionHasErrors(['claim' => 'This claim was decided already.']);
        $this->confirm($refused)->assertSessionHasErrors(['claim' => 'This claim was decided already.']);

        $this->assertSame($before, [$confirmed->fresh()->toArray(), $refused->fresh()->toArray()]);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_confirm_is_refused_when_the_author_list_changed(): void
    {
        $claim = $this->makeClaim($this->makeListedMember(), $this->abstract, 0);
        $this->abstract->authors = ['Carl Dahl', 'Anna Berg'];
        $this->abstract->save();

        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims')->assertSee('The author list changed since this claim');
        $this->confirm($claim)->assertSessionHasErrors(['claim' => 'The author list of this abstract changed since the claim. Refuse it and ask the member to claim again.']);
        $this->assertSame('open', $claim->fresh()->status);
        $this->assertSame(0, ContentLog::count());

        // A list that got shorter is a changed list too.
        $this->abstract->authors = ['Carl Dahl'];
        $this->abstract->save();
        $second = $this->makeClaim($this->makeMember(), $this->abstract, 0);
        $second->forceFill(['author_position' => 1, 'author_name' => 'Anna Berg'])->save();
        $this->confirm($second)->assertSessionHasErrors(['claim']);
        $this->refuse($claim)->assertSessionHas('status', 'Claim refused.');
    }

    public function test_a_team_member_cannot_decide_their_own_claim(): void
    {
        $claim = $this->makeClaim($this->team, $this->abstract, 0);

        $this->confirm($claim)->assertSessionHasErrors(['claim' => 'Another member of the conference team decides on your own claim.']);
        $this->refuse($claim)->assertSessionHasErrors(['claim' => 'Another member of the conference team decides on your own claim.']);
        $this->assertSame('open', $claim->fresh()->status);
        $this->assertSame(0, ContentLog::count());

        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims')->assertSee('This is your own claim.');
        // Another team member can decide it.
        $this->confirm($claim, User::factory()->withRoles(Role::ConferenceTeam)->create())->assertSessionHas('status', 'Claim confirmed.');
    }

    public function test_refuse_needs_a_reason(): void
    {
        $claim = $this->makeClaim($this->makeMember(), $this->abstract, 0);

        foreach (['', '   ', null, ['x']] as $bad) {
            $this->refuse($claim, $bad)->assertSessionHasErrors(['reason' => 'Write a reason. The member sees it.']);
        }
        $this->refuse($claim, str_repeat('r', 501))->assertSessionHasErrors(['reason' => 'The reason can be at most 500 characters.']);
        $this->assertSame('open', $claim->fresh()->status);

        $this->refuse($claim, '  Please ask the first author.  ')->assertSessionHas('status', 'Claim refused.');
        $claim->refresh();
        $this->assertSame('refused', $claim->status);
        $this->assertSame('Please ask the first author.', $claim->refusal_reason);
        $this->assertNotNull($claim->decided_at);
        $this->refuse($claim)->assertSessionHasErrors(['claim' => 'This claim was decided already.']);
    }

    public function test_the_reason_stays_in_the_field_of_its_own_claim(): void
    {
        $first = $this->makeClaim($this->makeMember(), $this->abstract, 0);
        $this->makeClaim($this->makeMember(), $this->abstract, 1);

        $this->actingAs($this->team)->followingRedirects()->post('/admin/conference/claimconf/claims/'.$first->id.'/refuse', ['reason' => ''])
            ->assertSee('Write a reason. The member sees it.')->assertSee('Not saved.');
    }

    public function test_refusing_a_confirmed_claim_removes_the_link(): void
    {
        $member = $this->makeListedMember();
        $claim = $this->makeClaim($member, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $this->actingAs($member)->get('/conferences/claimconf/abstracts/'.$this->abstract->id)->assertSee('Researcher page:');

        $this->refuse($claim, 'This was a mistake.')->assertSessionHas('status', 'Claim refused.');

        $claim->refresh();
        $this->assertSame('refused', $claim->status);
        $this->assertNull($claim->confirmed_position);
        $this->actingAs($member)->get('/conferences/claimconf/abstracts/'.$this->abstract->id)->assertDontSee('Researcher page:')->assertSee('This was a mistake.');
        // The position is free again for another member.
        $other = $this->makeClaim($this->makeListedMember('Rue', 'Fennimore'), $this->abstract, 0);
        $this->confirm($other)->assertSessionHas('status', 'Claim confirmed.');
    }

    public function test_a_decision_goes_back_to_the_list_it_came_from(): void
    {
        $claim = $this->makeClaim($this->makeMember(), $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/refuse', ['reason' => 'Undo.', 'status' => 'confirmed'])
            ->assertRedirect('/admin/conference/claimconf/claims?status=confirmed');
        $other = $this->makeClaim($this->makeMember(), $this->abstract, 1);
        $this->actingAs($this->team)->post('/admin/conference/claimconf/claims/'.$other->id.'/confirm', ['status' => 'evil'])
            ->assertRedirect('/admin/conference/claimconf/claims');
    }

    public function test_decision_empties_the_note(): void
    {
        $one = $this->makeClaim($this->makeMember(), $this->abstract, 0, ConferenceAbstractClaim::OPEN, 'Note one');
        $two = $this->makeClaim($this->makeMember(), $this->abstract, 1, ConferenceAbstractClaim::OPEN, 'Note two');

        $this->confirm($one);
        $this->refuse($two);

        $this->assertNull($one->fresh()->note);
        $this->assertNull($two->fresh()->note);
    }

    public function test_the_chip_and_the_conference_row_count_open_claims(): void
    {
        $this->actingAs($this->team)->get('/admin/conference')->assertOk()->assertDontSee('author claim');
        $this->makeClaim($this->makeMember(), $this->abstract, 0);
        $this->makeClaim($this->makeMember(), $this->abstract, 1);
        $this->makeClaim($this->makeMember(), $this->makeAbstract($this->conference, 'Third', ['X Y']), 0, ConferenceAbstractClaim::REFUSED);

        $this->actingAs($this->team)->get('/admin/conference')->assertSee('2 author claims waiting');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims')->assertSee('Author claims (2)');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/abstracts')->assertSee('Author claims (2)');
        $this->actingAs($this->team)->get('/admin/conference/claimconf/claims?status=refused')->assertSee('Refused (1)')->assertSee('Open (2)');

        $claim = ConferenceAbstractClaim::query()->open()->first();
        ConferenceAbstractClaim::query()->open()->where('id', '!=', $claim->id)->each(fn ($c) => $c->delete());
        $this->actingAs($this->team)->get('/admin/conference')->assertSee('1 author claim waiting');
    }

    public function test_log_lines_hold_ids_only_and_no_name_title_note_or_reason(): void
    {
        $member = $this->makeListedMember('Zelda', 'Uniquename');
        $one = $this->makeClaim($member, $this->abstract, 0, ConferenceAbstractClaim::OPEN, 'SECRETNOTE');
        $two = $this->makeClaim($this->makeMember(), $this->abstract, 1, ConferenceAbstractClaim::OPEN, 'SECRETNOTE2');

        $this->confirm($one);
        $this->refuse($two, 'SECRETREASON');

        $rows = ContentLog::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([ContentLog::KIND_ABSTRACT_CLAIM, ContentLog::CONFIRMED, $this->team->id, $one->id], [$rows[0]->kind, $rows[0]->action, $rows[0]->actor_id, $rows[0]->item_id]);
        $this->assertSame([ContentLog::KIND_ABSTRACT_CLAIM, ContentLog::REFUSED, $this->team->id, $two->id], [$rows[1]->kind, $rows[1]->action, $rows[1]->actor_id, $rows[1]->item_id]);
        $this->assertSame('Confirmed author claim '.$one->id, LogLines::describe('content', $rows[0]));
        $this->assertSame('Refused author claim '.$two->id, LogLines::describe('content', $rows[1]));
        $dump = json_encode(ContentLog::all()->toArray());
        foreach (['Uniquename', 'Zelda', 'SECRET', 'Claimed title', 'Anna Berg'] as $word) {
            $this->assertStringNotContainsString($word, $dump);
        }
    }

    public function test_a_refused_post_writes_no_log_line(): void
    {
        $claim = $this->makeClaim($this->makeMember(), $this->abstract, 0);
        $this->refuse($claim, '');
        $this->refuse($claim, 'x', $this->team);
        $this->assertSame(1, ContentLog::count());

        $this->confirm($claim)->assertSessionHasErrors();
        $this->assertSame(1, ContentLog::count());
    }
}
