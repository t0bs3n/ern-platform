<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\MemberAdminLog;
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
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
        $this->member = User::factory()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt', 'membership_end_requested_at' => now()->subDays(5)]);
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
}
