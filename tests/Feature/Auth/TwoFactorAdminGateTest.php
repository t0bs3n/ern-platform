<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** R1-29: an admin without confirmed two-factor reaches only the setup pages (SEC-08). */
class TwoFactorAdminGateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();
    }

    public function test_an_admin_without_two_factor_is_sent_to_setup_from_every_admin_address(): void
    {
        $admin = $this->admin();
        $before = [DB::table('users')->count(), DB::table('member_admin_log')->count(), DB::table('user_roles')->count()];
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin')) {
                continue;
            }
            // Every id is 1; the one letters-only part (the tab) is a word.
            $uri = str_replace('{tab}', 'abc', preg_replace('/\{(?!tab\})[^}]+\}/', '1', $route->uri()));
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->actingAs($admin)->call($method, '/'.$uri)
                    ->assertRedirect('/members/two-factor');
                $checked++;
            }
        }

        $this->assertGreaterThan(40, $checked);
        $this->assertSame($before, [DB::table('users')->count(), DB::table('member_admin_log')->count(), DB::table('user_roles')->count()]);
    }

    public function test_an_admin_without_two_factor_is_sent_to_setup_from_the_member_area_profile_and_home(): void
    {
        $admin = $this->admin();

        foreach (['/', '/members', '/members/profile', '/members/directory', '/saved', '/about', '/members/two-factor-challenge'] as $path) {
            $this->actingAs($admin)->get($path)->assertRedirect('/members/two-factor');
        }
    }

    public function test_an_admin_with_an_unconfirmed_setup_is_still_sent_to_setup(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['two_factor_confirmed_at' => null]);
        $this->assertNotNull($admin->two_factor_secret);

        $this->actingAs($admin)->get('/admin')->assertRedirect('/members/two-factor');
        $this->actingAs($admin)->get('/members')->assertRedirect('/members/two-factor');
    }

    public function test_an_admin_without_two_factor_can_open_setup_confirm_sign_out_and_the_password_check(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/members/two-factor')->assertOk()
            ->assertSee('Admins must use two-factor sign-in. Set it up now. Until then, this is the only page you can open.');
        $this->actingAs($admin)->post('/members/two-factor')->assertRedirect('/members/two-factor');
        $this->actingAs($admin)->get('/members/two-factor')->assertOk();
        $this->actingAs($admin)->post('/members/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($admin)->get('/members/two-factor/recovery-codes')->assertRedirect('/members/two-factor');
        $this->actingAs($admin)->get('/members/confirm-password')->assertOk();
        $this->actingAs($admin)->post('/members/confirm-password', ['password' => 'password'])->assertRedirect();

        $this->actingAs($admin)->post('/members/sign-out')->assertRedirect();
        $this->assertGuest();
    }

    public function test_an_admin_with_two_factor_opens_the_admin_area(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->actingAs($admin)->get('/members')->assertOk();
    }

    public function test_a_lecture_team_member_without_two_factor_is_not_forced(): void
    {
        $member = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->assertNull($member->two_factor_secret);
        $this->actingAs($member)->get('/admin')->assertOk();
        $this->actingAs($member)->get('/members')->assertOk();
    }

    public function test_a_plain_member_without_two_factor_is_not_forced(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members')->assertOk();
        $this->actingAs($member)->get('/members/profile')->assertOk();
    }

    public function test_a_member_who_is_given_the_admin_role_is_sent_to_setup_at_the_next_click(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->get('/members')->assertOk();

        $member->giveRole(Role::Admin);

        $this->actingAs($member->fresh())->get('/members')->assertRedirect('/members/two-factor');
    }

    public function test_the_gate_never_answers_403(): void
    {
        $admin = $this->admin();

        foreach (['/admin', '/admin/members', '/admin/system', '/members/profile', '/members/directory'] as $path) {
            $this->assertNotSame(403, $this->actingAs($admin)->get($path)->getStatusCode(), $path);
        }
        // Not even for an address that does not exist: the gate comes before the model is looked up.
        $this->actingAs($admin)->get('/admin/members/999999')->assertRedirect('/members/two-factor');
    }

    public function test_a_guest_is_not_touched_by_the_gate(): void
    {
        $this->get('/')->assertOk();
        $this->get('/admin')->assertRedirect('/members/sign-in');
    }
}
