<?php

namespace Tests\Feature\Admin;

use App\Assembly\UnfinishedVotes;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Assembly\MakesAssemblies;
use Tests\TestCase;

/** R8-10: starting and ending an assembly, and the attendance list in the Assembly tab. Invented members only. */
class AssemblyAttendanceTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function start(Assembly $assembly)
    {
        return $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/open');
    }

    private function add(Assembly $assembly, mixed $member)
    {
        return $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance', ['member' => $member instanceof User ? $member->id : $member]);
    }

    public function test_start_works_only_on_the_assemblys_day_in_its_zone(): void
    {
        $berlin = $this->assembly(Assembly::INVITED, '2027-03-12 18:00', 'Europe/Berlin');
        // 22:59 UTC is 23:59 on 11 March in Berlin; 23:00 UTC is midnight, the 12th.
        CarbonImmutable::setTestNow('2027-03-11 22:59:00');
        $this->start($berlin)->assertSessionHasErrors(['assembly' => 'An assembly can be started on its day only: 12 March 2027.']);
        $this->assertSame(Assembly::INVITED, $berlin->fresh()->status);

        CarbonImmutable::setTestNow('2027-03-11 23:00:00');
        $this->start($berlin)->assertRedirect('/admin/assembly/'.$berlin->id)->assertSessionHas('status', 'The assembly has started.');
        $fresh = $berlin->fresh();
        $this->assertSame(Assembly::OPEN, $fresh->status);
        $this->assertNotNull($fresh->opened_at);

        $late = $this->assembly(Assembly::INVITED, '2027-03-12 18:00', 'Europe/Berlin');
        CarbonImmutable::setTestNow('2027-03-12 23:00:00');
        $this->start($late)->assertSessionHasErrors('assembly');
        $this->assertSame(Assembly::INVITED, $late->fresh()->status);

        // New York: 03:00 UTC on the 13th is 22:00 on the 12th there; 05:00 UTC is midnight, the 13th.
        $ny = $this->assembly(Assembly::INVITED, '2027-03-12 20:00', 'America/New_York');
        CarbonImmutable::setTestNow('2027-03-13 05:00:00');
        $this->start($ny)->assertSessionHasErrors('assembly');
        CarbonImmutable::setTestNow('2027-03-13 03:00:00');
        $this->start($ny)->assertSessionHasNoErrors();
        $this->assertSame(Assembly::OPEN, $ny->fresh()->status);
    }

    public function test_start_is_refused_for_a_draft_an_open_an_ended_and_a_canceled_assembly(): void
    {
        CarbonImmutable::setTestNow('2027-03-12 12:00:00');
        foreach ([Assembly::DRAFT, Assembly::OPEN, Assembly::ENDED, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $before = $assembly->fresh()->toArray();
            $this->start($assembly)->assertSessionHasErrors(['assembly' => 'Only an invited assembly can be started.']);
            $this->assertSame($before, $assembly->fresh()->toArray());
        }
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_OPENED)->count());
    }

    public function test_end_sets_ended_and_freezes_the_list(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->add($assembly, $member);

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHas('status', 'The assembly has ended.');

        $fresh = $assembly->fresh();
        $this->assertSame(Assembly::ENDED, $fresh->status);
        $this->assertNotNull($fresh->ended_at);
        $row = AssemblyAttendance::first();
        $this->add($assembly, User::factory()->ordinary()->create())->assertSessionHasErrors(['attendance' => 'Nothing changed: the assembly is not in session.']);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance/'.$row->id.'/remove')->assertSessionHasErrors('attendance');
        $this->assertNull($row->fresh()->left_at);
        $this->assertSame(1, AssemblyAttendance::count());
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasErrors(['assembly' => 'Nothing changed: the assembly is not in session.']);
    }

    public function test_end_is_refused_while_a_vote_is_unfinished(): void
    {
        $this->app->instance(UnfinishedVotes::class, new class extends UnfinishedVotes
        {
            public function count(Assembly $assembly): int
            {
                return 1;
            }
        });
        $assembly = $this->assembly(Assembly::OPEN);

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasErrors(['assembly' => 'Close and confirm every vote first.']);

        $this->assertSame(Assembly::OPEN, $assembly->fresh()->status);
        $this->assertNull($assembly->fresh()->ended_at);
    }

    /** R8-11: the real count, next to the test with a fake above. */
    public function test_end_is_refused_with_a_real_open_vote(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->vote($assembly, AssemblyVote::OPEN);

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasErrors(['assembly' => 'Close and confirm every vote first.']);

        $this->assertSame(Assembly::OPEN, $assembly->fresh()->status);
        $this->assertSame(1, app(UnfinishedVotes::class)->count($assembly));
    }

    public function test_end_is_refused_with_a_real_closed_vote(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->vote($assembly, AssemblyVote::CLOSED);

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasErrors(['assembly' => 'Close and confirm every vote first.']);

        $this->assertSame(Assembly::OPEN, $assembly->fresh()->status);
    }

    public function test_end_works_when_every_vote_is_draft_confirmed_or_canceled(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        foreach ([AssemblyVote::DRAFT, AssemblyVote::CONFIRMED, AssemblyVote::CANCELED] as $position => $status) {
            $this->vote($assembly, $status, ['position' => $position + 1]);
        }
        $this->assertSame(0, app(UnfinishedVotes::class)->count($assembly));

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasNoErrors();

        $this->assertSame(Assembly::ENDED, $assembly->fresh()->status);
    }

    public function test_votes_of_another_assembly_do_not_block_the_end(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $other = $this->assembly(Assembly::OPEN);
        $this->vote($other, AssemblyVote::OPEN);
        $this->vote($other, AssemblyVote::CLOSED, ['position' => 2]);

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasNoErrors();

        $this->assertSame(Assembly::ENDED, $assembly->fresh()->status);
        $this->assertSame(2, app(UnfinishedVotes::class)->count($other));
    }

    public function test_an_admin_adds_a_member_while_open_with_added_by_and_a_log_line(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['first_name' => 'Ada', 'last_name' => 'Invented']);

        $this->add($assembly, $member)->assertRedirect('/admin/assembly/'.$assembly->id.'/attendance')->assertSessionHas('status', 'Ada Invented is on the attendance list.');

        $row = AssemblyAttendance::first();
        $this->assertSame([$member->id, 'Ada Invented', 'ordinary', $this->admin->id], [$row->user_id, $row->name, $row->kind, $row->added_by]);
        $this->assertNotNull($row->checked_in_at);
        $this->assertNull($row->left_at);
        $log = MemberAdminLog::where('action', MemberAdminLog::ATTENDANCE_ADDED)->firstOrFail();
        $this->assertSame([$this->admin->id, $member->id, 'assembly:'.$assembly->id], [$log->actor_id, $log->member_id, $log->detail]);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/attendance')->assertOk()->assertSee('added by an admin');
    }

    public function test_an_admin_adds_an_extraordinary_and_a_not_set_member(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->add($assembly, User::factory()->extraordinary()->create())->assertSessionHasNoErrors();
        $this->add($assembly, User::factory()->create())->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['extraordinary', null], AssemblyAttendance::pluck('kind')->all());
    }

    public function test_an_admin_cannot_add_an_ended_an_unapproved_or_a_leaving_member_or_an_unknown_id(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $bad = [
            User::factory()->ordinary()->create(['membership_ended_at' => now()]),
            User::factory()->ordinary()->unapproved()->create(),
            User::factory()->ordinary()->create(['membership_end_requested_at' => now()]),
        ];
        foreach ($bad as $member) {
            $this->add($assembly, $member)->assertSessionHasErrors(['attendance' => 'This member cannot be added.']);
        }
        foreach ([999999, 'abc', ['x'], '1; drop table users'] as $forged) {
            $this->add($assembly, $forged)->assertSessionHasErrors(['attendance' => 'This member cannot be added.']);
        }
        $this->assertSame(0, AssemblyAttendance::count());
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ATTENDANCE_ADDED)->count());
    }

    public function test_an_admin_removes_a_member_which_sets_left_and_keeps_the_row(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['first_name' => 'Bea', 'last_name' => 'Invented']);
        $this->add($assembly, $member);
        $row = AssemblyAttendance::first();

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance/'.$row->id.'/remove')
            ->assertSessionHas('status', 'Bea Invented was removed from the attendance list.');

        $this->assertSame(1, AssemblyAttendance::count());
        $this->assertNotNull($row->fresh()->left_at);
        $this->assertSame(0, AssemblyAttendance::present()->count());
        $log = MemberAdminLog::where('action', MemberAdminLog::ATTENDANCE_REMOVED)->firstOrFail();
        $this->assertSame([$this->admin->id, $member->id, 'assembly:'.$assembly->id], [$log->actor_id, $log->member_id, $log->detail]);
        // Adding again clears "left" and keeps the first time.
        $first = $row->fresh()->checked_in_at;
        $this->add($assembly, $member);
        $this->assertNull($row->fresh()->left_at);
        $this->assertEquals($first, $row->fresh()->checked_in_at);
        $this->assertSame(1, AssemblyAttendance::count());
    }

    public function test_removing_a_member_who_already_left_says_so(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->add($assembly, User::factory()->ordinary()->create(['first_name' => 'Bea', 'last_name' => 'Invented']));
        $row = AssemblyAttendance::first();
        $row->forceFill(['left_at' => now()])->save();

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance/'.$row->id.'/remove')
            ->assertSessionHas('status', 'Bea Invented was not on the attendance list.');

        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ATTENDANCE_REMOVED)->count());
    }

    public function test_the_count_line_leaves_out_a_member_whose_membership_ended_during_the_meeting(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $page = '/admin/assembly/'.$assembly->id.'/attendance';
        $this->add($assembly, User::factory()->ordinary()->create());
        $gone = User::factory()->ordinary()->create();
        $this->add($assembly, $gone);
        app(AnonymizeMember::class)($gone, now());

        $this->assertSame(1, AssemblyAttendance::present()->count());
        $this->actingAs($this->admin)->get($page)->assertSee('1 member present: 1 ordinary, 0 extraordinary');
    }

    public function test_remove_of_a_row_of_another_assembly_answers_404(): void
    {
        $one = $this->assembly(Assembly::OPEN);
        $two = $this->assembly(Assembly::OPEN);
        $this->add($two, User::factory()->ordinary()->create());
        $row = AssemblyAttendance::first();

        $this->actingAs($this->admin)->post('/admin/assembly/'.$one->id.'/attendance/'.$row->id.'/remove')->assertNotFound();
        $this->actingAs($this->admin)->post('/admin/assembly/'.$one->id.'/attendance/999999/remove')->assertNotFound();

        $this->assertNull($row->fresh()->left_at);
    }

    public function test_nothing_changes_before_start_or_after_end(): void
    {
        $member = User::factory()->ordinary()->create();
        foreach ([Assembly::INVITED, Assembly::ENDED] as $status) {
            $assembly = $this->assembly($status);
            $this->add($assembly, $member)->assertSessionHasErrors(['attendance' => 'Nothing changed: the assembly is not in session.']);
            $page = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/attendance')->assertOk();
            $page->assertSee('Changes are possible only while the assembly is in session.')->assertDontSee('Add a member')->assertDontSee('>Remove<', false);
        }
        $this->assertSame(0, AssemblyAttendance::count());
    }

    public function test_the_count_line_counts_present_only_by_copied_kind(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $page = '/admin/assembly/'.$assembly->id.'/attendance';
        $this->actingAs($this->admin)->get($page)->assertSee('0 members present: 0 ordinary, 0 extraordinary')->assertDontSee('kind not set');

        $ordinary = User::factory()->ordinary()->count(2)->create();
        $this->add($assembly, $ordinary[0]);
        $this->add($assembly, $ordinary[1]);
        $this->add($assembly, User::factory()->extraordinary()->create());
        $this->add($assembly, User::factory()->create());
        $left = User::factory()->ordinary()->create();
        $this->add($assembly, $left);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance/'.AssemblyAttendance::where('user_id', $left->id)->value('id').'/remove');

        $this->actingAs($this->admin)->get($page)->assertSee('4 members present: 2 ordinary, 1 extraordinary, 1 kind not set');
        // The copy is fixed at check-in: a later change of the account does not change the line.
        $ordinary[0]->forceFill(['membership_kind' => 'extraordinary'])->save();
        $this->actingAs($this->admin)->get($page)->assertSee('4 members present: 2 ordinary, 1 extraordinary, 1 kind not set');
    }

    public function test_the_search_finds_current_members_only_and_escapes_names(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $page = '/admin/assembly/'.$assembly->id.'/attendance';
        User::factory()->ordinary()->create(['first_name' => 'Zed<b>x', 'last_name' => 'Searchable']);
        User::factory()->ordinary()->create(['first_name' => 'Zoe', 'last_name' => 'Searchable', 'membership_ended_at' => now()]);
        User::factory()->ordinary()->create(['first_name' => 'Zia', 'last_name' => 'Searchable', 'membership_end_requested_at' => now()]);
        User::factory()->ordinary()->unapproved()->create(['first_name' => 'Zak', 'last_name' => 'Searchable']);
        $here = User::factory()->ordinary()->create(['first_name' => 'Zan', 'last_name' => 'Searchable']);
        $this->add($assembly, $here);

        $response = $this->actingAs($this->admin)->get($page.'?q=Searchable')->assertOk();
        $response->assertSee('Zed&lt;b&gt;x Searchable', false)->assertDontSee('Zed<b>x', false)
            ->assertDontSee('Zoe Searchable')->assertDontSee('Zia Searchable')->assertDontSee('Zak Searchable');
        // Zan is on the list (the table), but is not offered as a hit again.
        $this->assertSame(1, substr_count($response->getContent(), 'name="member"'));
        $this->actingAs($this->admin)->get($page.'?q=%25')->assertOk()->assertSee('No member found who is not on the list already.');
        $this->actingAs($this->admin)->get($page.'?q[]=x')->assertOk();
    }

    public function test_the_search_shows_at_most_20_hits_and_cuts_the_word_at_100_characters(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        User::factory()->ordinary()->count(25)->create(['last_name' => 'Manyhits']);

        $response = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/attendance?q=Manyhits')->assertOk();
        $this->assertSame(20, substr_count($response->getContent(), 'name="member"'));
        $long = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/attendance?q='.str_repeat('a', 300))->assertOk();
        $this->assertStringNotContainsString(str_repeat('a', 101), $long->getContent());
    }

    public function test_log_lines_hold_ids_only(): void
    {
        CarbonImmutable::setTestNow('2027-03-12 12:00:00');
        $assembly = $this->assembly(Assembly::INVITED, '2027-03-12 18:00', 'Europe/Berlin', ['title' => 'Secret Title Words']);
        $member = User::factory()->ordinary()->create();
        $this->start($assembly);
        $this->add($assembly, $member);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/attendance/'.AssemblyAttendance::first()->id.'/remove');
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end');

        $lines = MemberAdminLog::whereIn('action', [MemberAdminLog::ASSEMBLY_OPENED, MemberAdminLog::ASSEMBLY_ENDED, MemberAdminLog::ATTENDANCE_ADDED, MemberAdminLog::ATTENDANCE_REMOVED])->orderBy('id')->get();
        $this->assertSame(['assembly_opened', 'attendance_added', 'attendance_removed', 'assembly_ended'], $lines->pluck('action')->all());
        foreach ($lines as $line) {
            $this->assertSame('assembly:'.$assembly->id, $line->detail);
            $this->assertSame($this->admin->id, $line->actor_id);
            $this->assertStringNotContainsString('Secret', json_encode($line->toArray()));
        }
        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()->assertSee('Started a General Assembly')->assertSee('Ended a General Assembly');
    }

    public function test_the_assembly_page_shows_the_right_buttons_for_each_status(): void
    {
        $invited = $this->assembly(Assembly::INVITED);
        $open = $this->assembly(Assembly::OPEN);
        $ended = $this->assembly(Assembly::ENDED);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$invited->id)->assertSee('Start the assembly')->assertDontSee('End the assembly');
        $this->actingAs($this->admin)->get('/admin/assembly/'.$open->id)->assertSee('End the assembly')->assertSee('>Attendance<', false)->assertDontSee('Start the assembly');
        $this->actingAs($this->admin)->get('/admin/assembly/'.$ended->id)->assertDontSee('End the assembly')->assertDontSee('Start the assembly');
    }
}
