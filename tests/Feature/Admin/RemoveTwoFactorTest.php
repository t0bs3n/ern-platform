<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R1-29: an admin removes another member's two-factor sign-in on the member's page. */
class RemoveTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->withTwoFactor()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt']);
    }

    private function url(?User $member = null): string
    {
        return '/admin/members/'.($member ?? $this->member)->id.'/two-factor';
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_an_admin_removes_another_members_two_factor(): void
    {
        $this->fresh()->actingAs($this->admin)->from('/admin/members/'.$this->member->id)->delete($this->url())
            ->assertRedirect('/admin/members/'.$this->member->id)
            ->assertSessionHas('status', 'Two-factor sign-in removed for Lukas Brandt.');

        $member = $this->member->fresh();
        $this->assertNull($member->two_factor_secret);
        $this->assertNull($member->two_factor_recovery_codes);
        $this->assertNull($member->two_factor_confirmed_at);

        $log = MemberAdminLog::where('action', 'two_factor_removed')->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame($this->member->id, $log->member_id);
        $this->assertNull($log->role);
        $this->assertNull($log->detail);
        $this->assertSame(1, MemberAdminLog::count());
    }

    public function test_removing_asks_for_the_password_after_15_minutes(): void
    {
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)
            ->delete($this->url())->assertRedirect('/members/confirm-password');

        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_plain_member_is_refused_with_403(): void
    {
        $this->fresh()->actingAs(User::factory()->create())->delete($this->url())->assertForbidden();
        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_every_role_without_admin_is_refused_with_403(): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::Admin) {
                continue;
            }
            // Team roles open the admin area but do not manage members, so this is the person who
            // manages something without being admin.
            $user = User::factory()->withRoles($role)->create();
            $this->fresh()->actingAs($user)->delete($this->url())->assertForbidden();
        }

        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_an_editor_is_refused_with_403(): void
    {
        $this->fresh()->actingAs(User::factory()->withRoles(Role::Editor)->create())->delete($this->url())->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->delete($this->url())->assertRedirect('/members/sign-in');
        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_admin_without_two_factor_is_sent_to_setup(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();

        $this->fresh()->actingAs($admin)->delete($this->url())->assertRedirect('/members/two-factor');
        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_admin_cannot_remove_their_own_here(): void
    {
        $this->fresh()->actingAs($this->admin)->delete($this->url($this->admin))
            ->assertRedirect('/admin/members/'.$this->admin->id)
            ->assertSessionHas('status', 'Change your own two-factor sign-in under My details.');

        $this->assertTrue($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_member_without_two_factor_gets_the_plain_status(): void
    {
        $other = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Neumann']);

        $this->fresh()->actingAs($this->admin)->delete($this->url($other))
            ->assertSessionHas('status', 'Mia Neumann has no two-factor sign-in.');
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_an_unapproved_or_unknown_member_answers_404(): void
    {
        $applicant = User::factory()->unapproved()->create();

        $this->fresh()->actingAs($this->admin)->delete($this->url($applicant))->assertNotFound();
        $this->fresh()->actingAs($this->admin)->delete('/admin/members/999999/two-factor')->assertNotFound();
    }

    public function test_the_member_page_shows_the_status_but_never_the_key_or_codes(): void
    {
        $this->member->forceFill(['two_factor_confirmed_at' => '2026-12-01 10:00:00'])->save();

        $page = $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('Two-factor sign-in')
            ->assertSee('On since 1 December 2026.')
            ->assertSee('Remove two-factor sign-in')
            ->assertSee('For a member who lost their phone and their recovery codes. They then sign in with the password alone. An admin sets it up again at the next sign-in.')
            ->assertDontSee(UserFactory::TEST_TWO_FACTOR_SECRET);
        foreach (UserFactory::TEST_RECOVERY_CODES as $code) {
            $page->assertDontSee($code);
        }

        $other = User::factory()->create();
        $this->actingAs($this->admin)->get('/admin/members/'.$other->id)->assertOk()
            ->assertSee('Not set up.')->assertDontSee('Remove two-factor sign-in');

        $this->actingAs($this->admin)->get('/admin/members/'.$this->admin->id)->assertOk()
            ->assertSee('Change your own two-factor sign-in under My details.')
            ->assertDontSee('Remove two-factor sign-in');
    }

    public function test_a_started_but_unconfirmed_setup_shows_as_not_set_up(): void
    {
        $started = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);

        $this->actingAs($this->admin)->get('/admin/members/'.$started->id)->assertOk()
            ->assertSee('Not set up.')->assertDontSee('Remove two-factor sign-in');
    }
}
