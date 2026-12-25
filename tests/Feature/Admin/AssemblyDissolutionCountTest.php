<?php

namespace Tests\Feature\Admin;

use App\Assembly\CastBallot;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Assembly\MakesAssemblies;
use Tests\TestCase;

/** R8-38: a dissolution vote stores the members present and the members of ERN when it closes, and the card and the sheet show them. Invented members only. */
class AssemblyDissolutionCountTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private User $admin;

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
        $this->assembly = $this->assembly(Assembly::OPEN);
    }

    /** Two ordinary and two extraordinary members present, three ordinary absent, one present who ended the membership (counted nowhere). */
    private function members(): void
    {
        $this->attend($this->assembly, $this->member('ordinary'));
        $this->attend($this->assembly, $this->member('ordinary'));
        $this->attend($this->assembly, $this->member('extraordinary'));
        $this->attend($this->assembly, $this->member('extraordinary'));
        $this->member('ordinary');
        $this->member('ordinary');
        $this->member('ordinary');
        $ended = $this->member('ordinary');
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $this->attend($this->assembly, $ended);
    }

    private function member(string $kind): User
    {
        return User::factory()->{$kind}()->create();
    }

    private function dissolution(string $topic = 'dissolution'): AssemblyVote
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['topic' => $topic, 'majority' => $topic === 'dissolution' ? 'three_quarters' : 'simple']);
        $voter = $this->voter($this->assembly);
        $this->assertNull(app(CastBallot::class)->question($voter, $vote, 'yes'));

        return $vote;
    }

    private function close(AssemblyVote $vote): void
    {
        $this->actingAs($this->admin)->post('/admin/assembly/'.$this->assembly->id.'/votes/'.$vote->id.'/close')->assertSessionHasNoErrors();
    }

    private function page(AssemblyVote $vote)
    {
        return $this->actingAs($this->admin)->get('/admin/assembly/'.$this->assembly->id.'/votes/'.$vote->id);
    }

    private function sheet()
    {
        return $this->actingAs($this->admin)->get('/admin/assembly/'.$this->assembly->id.'/result-sheet');
    }

    public function test_closing_stores_the_numbers_and_the_card_and_the_sheet_show_them(): void
    {
        $this->members();
        // Somebody at another assembly is a member, but not present here (R1-84).
        $elsewhere = $this->member('extraordinary');
        $this->attend($this->assembly(Assembly::OPEN), $elsewhere);
        $vote = $this->dissolution();
        // The voter is the third ordinary present member and counts too: present 5 (3 ordinary), members 10 (6 ordinary, the admin has no kind).
        $this->close($vote);

        $row = $vote->fresh();
        $this->assertSame([5, 3, 10, 6], [$row->present_all_count, $row->present_ordinary_count, $row->members_count, $row->ordinary_members_count]);
        $line = 'Members present: 5 (ordinary: 3). Members of ERN: 10 (ordinary: 6). Three quarters of the ordinary members: 5. The chair checks the attendance (statutes § 14) and records it in the minutes.';
        $this->page($vote)->assertOk()->assertSee($line, false);
        $row->forceFill(['status' => AssemblyVote::CONFIRMED])->save();
        $this->sheet()->assertOk()->assertSee($line, false);
    }

    public function test_the_member_who_ended_the_membership_and_the_one_who_asked_to_end_it_are_not_counted(): void
    {
        $this->members();
        $asked = $this->member('ordinary');
        $asked->forceFill(['membership_end_requested_at' => now()])->save();
        $this->attend($this->assembly, $asked);
        $vote = $this->dissolution();
        $this->close($vote);

        $this->assertSame(9, $vote->fresh()->members_count);
        $this->assertSame(5, $vote->fresh()->present_all_count);
    }

    public function test_three_quarters_is_rounded_up(): void
    {
        $this->members();
        $vote = $this->dissolution();
        $this->close($vote);
        $vote->forceFill(['ordinary_members_count' => 5])->save();

        $this->page($vote)->assertSee('Three quarters of the ordinary members: 4.', false);
        $vote->forceFill(['ordinary_members_count' => 8])->save();
        $this->page($vote)->assertSee('Three quarters of the ordinary members: 6.', false);
        $vote->forceFill(['ordinary_members_count' => 0])->save();
        $this->page($vote)->assertSee('Three quarters of the ordinary members: 0.', false);
    }

    public function test_other_topics_store_and_show_nothing(): void
    {
        $this->members();
        $vote = $this->dissolution('statutes');
        $this->close($vote);

        $row = $vote->fresh();
        $this->assertNull($row->present_all_count);
        $this->assertNull($row->members_count);
        $this->page($vote)->assertOk()->assertDontSee('Members of ERN', false)->assertDontSee('Three quarters of the ordinary members', false);
    }

    public function test_later_changes_never_change_the_numbers(): void
    {
        $this->members();
        $vote = $this->dissolution();
        $this->close($vote);
        $before = $vote->fresh()->only(['present_all_count', 'present_ordinary_count', 'members_count', 'ordinary_members_count']);

        AssemblyAttendance::query()->update(['left_at' => now()]);
        User::query()->where('id', '!=', $this->admin->id)->update(['membership_ended_at' => now()]);
        $this->member('ordinary');
        $this->page($vote)->assertOk()->assertSee('Members of ERN: '.$before['members_count'].' (ordinary: '.$before['ordinary_members_count'].')', false);
        $this->assertSame($before, $vote->fresh()->only(['present_all_count', 'present_ordinary_count', 'members_count', 'ordinary_members_count']));
    }

    public function test_a_vote_closed_before_the_task_shows_no_line(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::CLOSED, [
            'topic' => 'dissolution', 'majority' => 'three_quarters', 'present_count' => 2, 'ballots_count' => 2, 'yes_count' => 2, 'no_count' => 0, 'abstain_count' => 0, 'passed' => true,
        ]);

        $this->page($vote)->assertOk()->assertSee('Ordinary members present and entitled: 2', false)->assertDontSee('Members of ERN', false);
    }

    public function test_access_is_unchanged(): void
    {
        $this->members();
        $vote = $this->dissolution();
        $this->close($vote);

        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin/assembly/'.$this->assembly->id.'/votes/'.$vote->id)->assertForbidden();
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin/assembly/'.$this->assembly->id.'/result-sheet')->assertForbidden();
        $this->get('/logout');
        auth()->logout();
        $this->get('/admin/assembly/'.$this->assembly->id.'/result-sheet')->assertRedirect();
    }

    public function test_the_member_page_shows_the_card_to_a_member(): void
    {
        $this->members();
        $vote = $this->dissolution();
        $this->close($vote);
        $member = User::factory()->ordinary()->create();
        $this->attend($this->assembly, $member);

        $response = $this->actingAs($member)->get(route('members.assemblies.show', $this->assembly->id));
        $response->assertOk()->assertSee('Members of ERN: 9 (ordinary: 6)', false);
    }
}
