<?php

namespace Tests\Feature\Assembly;

use App\Assembly\PageState;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R8-10: a member checks in and leaves. Invented members only. */
class AttendanceTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private function present(User $member, Assembly $assembly, array $data = [])
    {
        return $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/present', $data);
    }

    private function leave(User $member, Assembly $assembly)
    {
        return $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/leave');
    }

    public function test_a_member_checks_in_and_the_name_and_kind_are_copied(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['first_name' => 'Cleo', 'last_name' => 'Invented']);

        $this->present($member, $assembly)->assertRedirect('/members/assemblies/'.$assembly->id)->assertSessionMissing('status');

        $row = AssemblyAttendance::sole();
        $this->assertSame([$assembly->id, $member->id, 'Cleo Invented', 'ordinary', null], [$row->assembly_id, $row->user_id, $row->name, $row->kind, $row->added_by]);
        $this->assertNotNull($row->checked_in_at);
        $this->assertNull($row->left_at);
        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertSee('You are on the attendance list.')->assertSee('I am leaving the assembly');
        $this->assertSame(0, MemberAdminLog::where('action', 'like', 'attendance%')->count());
    }

    public function test_check_in_leave_and_come_back_clears_left_and_keeps_one_row(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->present($member, $assembly);
        $first = AssemblyAttendance::sole()->checked_in_at;

        $this->leave($member, $assembly)->assertRedirect('/members/assemblies/'.$assembly->id);
        $this->assertNotNull(AssemblyAttendance::sole()->left_at);
        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)
            ->assertSee('You left the assembly. Press "I am present" when you are back.', false)->assertSee('I am present');

        $member->forceFill(['first_name' => 'Renamed'])->save();
        $this->present($member, $assembly);
        $row = AssemblyAttendance::sole();
        $this->assertNull($row->left_at);
        $this->assertEquals($first, $row->checked_in_at);
        $this->assertStringStartsWith('Renamed', $row->name);
    }

    public function test_leaving_without_being_on_the_list_changes_nothing(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->leave(User::factory()->ordinary()->create(), $assembly)->assertSessionHasNoErrors();
        $this->assertSame(0, AssemblyAttendance::count());
    }

    public function test_a_double_check_in_makes_one_row(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->present($member, $assembly);
        $this->present($member, $assembly)->assertSessionHasNoErrors();

        $this->assertSame(1, AssemblyAttendance::count());
    }

    public function test_an_extraordinary_and_a_not_set_member_can_check_in(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->present(User::factory()->extraordinary()->create(), $assembly)->assertSessionHasNoErrors();
        $this->present(User::factory()->create(), $assembly)->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['extraordinary', null], AssemblyAttendance::pluck('kind')->all());
    }

    public function test_a_member_who_sent_end_my_membership_cannot_check_in(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['membership_end_requested_at' => now()]);

        $this->present($member, $assembly)->assertSessionHasErrors(['attendance' => 'You left ERN. You are not on the attendance list.']);
        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertSee('You left ERN. You are not on the attendance list.')->assertDontSee('I am present');

        $this->assertSame(0, AssemblyAttendance::count());
    }

    public function test_the_member_form_has_no_member_id_and_a_posted_user_id_is_ignored(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $me = User::factory()->ordinary()->create();
        $other = User::factory()->ordinary()->create();

        $html = $this->actingAs($me)->get('/members/assemblies/'.$assembly->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('name="member"', $html);
        $this->assertStringNotContainsString('name="user_id"', $html);

        $this->present($me, $assembly, ['user_id' => $other->id, 'member' => $other->id, 'added_by' => $other->id]);

        $row = AssemblyAttendance::sole();
        $this->assertSame($me->id, $row->user_id);
        $this->assertNull($row->added_by);
    }

    public function test_nothing_changes_before_start_or_after_end(): void
    {
        $member = User::factory()->ordinary()->create();
        foreach ([Assembly::INVITED, Assembly::ENDED] as $status) {
            $assembly = $this->assembly($status);
            $this->present($member, $assembly)->assertSessionHasErrors(['attendance' => 'Nothing changed: the assembly is not in session.']);
            $this->leave($member, $assembly)->assertSessionHasErrors(['attendance' => 'Nothing changed: the assembly is not in session.']);
            $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertDontSee('I am present');
        }
        $this->assertSame(0, AssemblyAttendance::count());
    }

    public function test_a_refusal_after_the_end_is_shown_on_the_page(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->present($member, $assembly);
        $assembly->forceFill(['status' => Assembly::ENDED, 'ended_at' => now()])->save();
        $page = '/members/assemblies/'.$assembly->id;

        $this->actingAs($member)->from($page)->post($page.'/present')->assertRedirect($page);
        $this->actingAs($member)->get($page)->assertSee('Nothing changed: the assembly is not in session.');
        $this->actingAs($member)->from($page)->post($page.'/leave');
        $this->actingAs($member)->get($page)->assertSee('Nothing changed: the assembly is not in session.');
    }

    public function test_the_sentence_on_the_attendance_list_shows_once_after_checking_in(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $page = '/members/assemblies/'.$assembly->id;

        $this->present($member, $assembly)->assertRedirect($page);
        $html = $this->actingAs($member)->get($page)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'You are on the attendance list.'));
    }

    public function test_the_page_number_ignores_a_member_whose_membership_ended(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->present($member, $assembly);
        $other = User::factory()->ordinary()->create();
        $this->present($other, $assembly);
        $before = PageState::of($assembly);

        app(AnonymizeMember::class)($member, now());

        $this->assertNotSame($before, PageState::of($assembly->fresh()));
    }

    public function test_leaving_after_the_end_keeps_the_list_as_it_was(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->present($member, $assembly);
        $assembly->forceFill(['status' => Assembly::ENDED, 'ended_at' => now()])->save();

        $this->leave($member, $assembly)->assertSessionHasErrors('attendance');

        $this->assertNull(AssemblyAttendance::sole()->left_at);
    }

    public function test_a_draft_or_canceled_assembly_answers_404(): void
    {
        $member = User::factory()->ordinary()->create();
        foreach ([Assembly::DRAFT, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $this->present($member, $assembly)->assertNotFound();
            $this->leave($member, $assembly)->assertNotFound();
        }
        $this->actingAs($member)->post('/members/assemblies/999999/present')->assertNotFound();
        $this->assertSame(0, AssemblyAttendance::count());
    }

    public function test_the_attendance_table_has_no_vote_column(): void
    {
        $this->assertSame(['id', 'assembly_id', 'user_id', 'name', 'kind', 'checked_in_at', 'left_at', 'added_by', 'removed_by'], Schema::getColumnListing('assembly_attendance'));
        $nullable = collect(Schema::getColumns('assembly_attendance'))->pluck('nullable', 'name');
        $this->assertTrue((bool) $nullable['checked_in_at']);
        $this->assertTrue((bool) $nullable['left_at']);
    }

    public function test_the_presence_posts_are_limited(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $other = User::factory()->ordinary()->create();
        for ($i = 0; $i < 10; $i++) {
            $this->present($member, $assembly)->assertRedirect();
        }

        $this->present($member, $assembly)->assertStatus(429);
        $this->leave($member, $assembly)->assertStatus(429);
        $this->present($other, $assembly)->assertRedirect();
    }

    public function test_the_page_without_scripts_shows_the_buttons_as_forms(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $present = '<form method="POST" action="'.url('/members/assemblies/'.$assembly->id.'/present').'">';
        $leave = '<form method="POST" action="'.url('/members/assemblies/'.$assembly->id.'/leave').'">';

        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertSee($present, false)->assertSee('I am present')->assertDontSee($leave, false);
        $this->present($member, $assembly);
        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertSee($leave, false)->assertDontSee($present, false);
    }

    public function test_the_page_holds_no_name_of_another_member(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $this->present(User::factory()->ordinary()->create(['first_name' => 'Hidden', 'last_name' => 'Personname']), $assembly);

        $this->actingAs(User::factory()->ordinary()->create())->get('/members/assemblies/'.$assembly->id)->assertDontSee('Personname');
    }

    public function test_the_copied_name_stays_after_the_membership_ends_and_the_link_is_gone(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['first_name' => 'Dora', 'last_name' => 'Invented']);
        $this->present($member, $assembly);

        app(AnonymizeMember::class)($member, now());

        $row = AssemblyAttendance::sole();
        $this->assertNull($row->user_id);
        $this->assertSame('Dora Invented', $row->name);
        $this->assertSame('ordinary', $row->kind);
        $this->assertSame(0, AssemblyAttendance::present()->count());
    }

    public function test_download_my_data_lists_the_assemblies_attended(): void
    {
        $assembly = $this->assembly(Assembly::OPEN, '2027-03-12 18:00', 'Europe/Berlin', ['title' => 'Invented General Assembly']);
        $other = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $stranger = User::factory()->ordinary()->create(['first_name' => 'Notmine', 'last_name' => 'Stranger']);
        $this->present($member, $assembly);
        $this->present($stranger, $other);
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->post('/admin/assembly/'.$other->id.'/attendance', ['member' => $member->id]);

        $data = $this->actingAs($member)->get('/members/profile/data')->assertOk()->json('assemblies_attended');

        $this->assertCount(2, $data);
        $this->assertSame('Invented General Assembly', $data[0]['assembly']);
        $this->assertSame('2027-03-12', $data[0]['date']);
        $this->assertNotEmpty($data[0]['checked_in_at']);
        $this->assertNull($data[0]['left_at']);
        $this->assertFalse($data[0]['added_by_an_admin']);
        $this->assertTrue($data[1]['added_by_an_admin']);
        $this->assertStringNotContainsString('Notmine', json_encode($data));
        $this->assertStringNotContainsString('"added_by":', json_encode($data));
    }
}
