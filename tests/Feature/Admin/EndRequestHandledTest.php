<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R1-31: "Mark as handled" and the overview lines about waiting requests. */
class EndRequestHandledTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['approved_at' => now()->subYear()]);
        $this->member = User::factory()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt', 'approved_at' => now()->subYear(), 'membership_end_requested_at' => now()->subDays(5)]);
    }

    private function url(?User $member = null): string
    {
        return '/admin/members/'.($member ?? $this->member)->id.'/end-request';
    }

    public function test_an_admin_marks_a_request_as_handled(): void
    {
        $this->actingAs($this->admin)->delete($this->url())
            ->assertRedirect('/admin/members/'.$this->member->id)
            ->assertSessionHas('status', 'The request is marked as handled. The membership continues.');

        $member = $this->member->fresh();
        $this->assertNull($member->membership_end_requested_at);
        $this->assertTrue($member->isApproved());
        $this->assertSame('Lukas', $member->first_name);
        $this->assertTrue($member->hasRole(Role::Member));

        $log = MemberAdminLog::sole();
        $this->assertSame('end_request_closed', $log->action);
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame($this->member->id, $log->member_id);
        $this->assertNull($log->role);
        $this->assertNull($log->detail);
    }

    public function test_marking_as_handled_does_not_ask_for_the_password(): void
    {
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)
            ->delete($this->url())->assertRedirect('/admin/members/'.$this->member->id);

        $this->assertNull($this->member->fresh()->membership_end_requested_at);
    }

    public function test_without_an_open_request_nothing_is_logged(): void
    {
        $other = User::factory()->create();

        $this->actingAs($this->admin)->delete($this->url($other))->assertSessionHas('status', 'There is no open request.');

        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_plain_member_is_refused_with_403(): void
    {
        $this->actingAs(User::factory()->create())->delete($this->url())->assertForbidden();
        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
    }

    public function test_every_role_without_manage_members_is_refused_with_403(): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::Admin) {
                continue;
            }
            $this->actingAs(User::factory()->withRoles($role)->create())->delete($this->url())->assertForbidden();
        }

        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->delete($this->url())->assertRedirect('/members/sign-in');
        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
    }

    public function test_the_attention_line_counts_waiting_requests_and_links_the_oldest(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSee('1 member has left and waits to be ended')
            ->assertSee('Owner: Admin')
            ->assertSee('Open the member')
            ->assertSee('href="'.url('/admin/members/'.$this->member->id).'"', false);

        $older = User::factory()->create(['membership_end_requested_at' => now()->subDays(9)]);

        $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSee('2 members have left and wait to be ended')
            ->assertSee('href="'.url('/admin/members/'.$older->id).'"', false)
            ->assertDontSee('href="'.url('/admin/members/'.$this->member->id).'"', false);
    }

    public function test_the_21_day_warning_appears_only_after_21_days(): void
    {
        $warning = 'A member left more than 21 days ago and is not ended yet. Data protection law allows one month.';
        $this->travelTo(now()->setTime(12, 0));
        $this->member->forceFill(['membership_end_requested_at' => now()->subDays(21)->addMinute()])->save();

        $this->actingAs($this->admin)->get('/admin')->assertDontSee($warning)->assertSee('1 member has left and waits to be ended');

        $this->travel(2)->minutes();

        $this->actingAs($this->admin)->get('/admin')->assertSeeInOrder([$warning, '1 member has left and waits to be ended']);
    }

    public function test_editors_and_reviewers_see_neither_line(): void
    {
        $this->member->forceFill(['membership_end_requested_at' => now()->subDays(30)])->save();

        foreach ([Role::Editor, Role::Reviewer] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin')->assertOk()
                ->assertDontSee('end a membership')
                ->assertDontSee('21 days');
        }
    }

    /** An assembly whose invitation went out. */
    private function invitation(array $mailing = [], string $status = Assembly::INVITED): MemberMailing
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented assembly', 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => now()->addDays(30),
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => $status]);
        $assembly->save();
        $row = (new MemberMailing)->fill(['subject' => 'Invitation', 'body' => ''])->forceFill($mailing + ['kind' => 'invitation', 'assembly_id' => $assembly->id,
            'status' => MemberMailing::SENT, 'finished_at' => now()->subDays(2), 'cursor_user_id' => 1000000]);
        $row->save();
        $assembly->forceFill(['invitation_mailing_id' => $row->id])->save();

        return $row;
    }

    public function test_a_member_who_stays_after_the_invitation_went_out_is_listed_to_be_invited_by_letter(): void
    {
        $mailing = $this->invitation();

        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()->assertDontSee('Lukas Brandt');
        $this->actingAs($this->admin)->delete($this->url())->assertSessionHas('status', fn (string $text) => str_contains($text, 'Invite them by letter'));

        $this->assertSame([[$mailing->id, $this->member->id, 'missed']], MemberMailingFailure::all()->map(fn ($row) => [$row->mailing_id, $row->user_id, $row->reason])->all());
        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('Not invited yet, because they had asked to end their membership and then stayed (1):')->assertSee('Lukas Brandt');
        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSee('1 member is invited in writing to Invented assembly');
    }

    public function test_only_an_invitation_that_went_past_the_member_counts(): void
    {
        $this->invitation(['finished_at' => now()->subDays(6)]); // before the request: they got it
        $this->invitation([], Assembly::ENDED);
        $this->invitation(['status' => MemberMailing::SENDING, 'finished_at' => null, 'cursor_user_id' => $this->member->id - 1]); // their turn is still to come
        $this->actingAs($this->admin)->delete($this->url())->assertSessionHas('status', 'The request is marked as handled. The membership continues.');
        $this->assertSame(0, MemberMailingFailure::count());

        $this->member->forceFill(['membership_end_requested_at' => now()])->save();
        $passed = $this->invitation(['status' => MemberMailing::SENDING, 'finished_at' => null, 'cursor_user_id' => $this->member->id]);
        $this->actingAs($this->admin)->delete($this->url())->assertRedirect();
        $this->assertSame([$passed->id], MemberMailingFailure::pluck('mailing_id')->all());
    }

    public function test_a_member_imported_after_the_invitation_is_listed_although_member_since_is_older(): void
    {
        $this->invitation();
        User::factory()->create(['first_name' => 'Ina', 'last_name' => 'Imported', 'approved_at' => now()->subYears(3), 'imported_at' => now()]);
        User::factory()->create(['first_name' => 'Olga', 'last_name' => 'Older', 'approved_at' => now()->subYears(3), 'imported_at' => now()->subYear()]);

        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()->assertSee('Ina Imported')->assertDontSee('Olga Older');
    }
}
