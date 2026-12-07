<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Change password under My details (R1-30). */
class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'the-old-password-2026';

    private const NEW = 'A-new-password-2026';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['password' => Hash::make(self::OLD)]);
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW];
    }

    /** Device B signs in and clicks once, so its session holds the password hash. Returns its session data. */
    private function deviceB(): array
    {
        $this->post('/members/sign-in', ['email' => $this->member->email, 'password' => self::OLD])->assertRedirect();
        $this->get('/members')->assertOk();

        return session()->all();
    }

    /** Goes back to device B: its stored session as it was, on a fresh request. */
    private function backToDeviceB(array $data): void
    {
        $this->app['auth']->forgetGuards();
        session()->flush();
        session()->put($data);
    }

    public function test_the_profile_shows_both_forms_with_their_wording(): void
    {
        $response = $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('Change password')
            ->assertSee('Afterwards you stay signed in here and are signed out everywhere else.')
            ->assertSee('Current password')
            ->assertSee('New password')
            ->assertSee('At least eight characters.')
            ->assertSee('Repeat the password')
            ->assertSee('Signed in elsewhere')
            ->assertSee('Signed in on a shared or lost computer? Sign out there from here. You stay signed in on this device.')
            ->assertSee('Sign out my other sessions');

        $html = $response->getContent();
        // No password value anywhere, no member id and no e-mail field in the two forms.
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="password"[^>]*value=/', $html);
        foreach ([route('members.profile.password'), route('members.profile.other-sessions')] as $action) {
            $this->assertSame(1, preg_match('/<form[^>]*action="'.preg_quote($action, '/').'".*?<\/form>/s', $html, $form));
            $this->assertStringNotContainsString('type="hidden"', preg_replace('/<input type="hidden" name="(_token|_method)"[^>]*>/', '', $form[0]));
            $this->assertStringNotContainsString('name="email"', $form[0]);
            $this->assertStringNotContainsString('name="id"', $form[0]);
            $this->assertStringNotContainsString('name="user_id"', $form[0]);
        }
    }

    public function test_a_member_changes_the_password_with_the_right_current_one(): void
    {
        $this->actingAs($this->member)->put('/members/profile/password', $this->form())
            ->assertRedirect(route('members.profile'))
            ->assertSessionHas('status', 'Your new password is saved. Your other sessions are signed out.');

        $this->assertTrue(Hash::check(self::NEW, $this->member->fresh()->password));
        $this->assertFalse(Hash::check(self::OLD, $this->member->fresh()->password));
    }

    public function test_a_wrong_current_password_is_refused_and_nothing_changes(): void
    {
        $hash = $this->member->password;

        $this->actingAs($this->member)->from('/members/profile')->put('/members/profile/password', $this->form(['current_password' => 'not-the-password']))
            ->assertRedirect('/members/profile')
            ->assertSessionHasErrors(['current_password' => 'The password is not right.'], null, 'updatePassword');

        $this->assertSame($hash, $this->member->fresh()->password);
        $this->actingAs($this->member)->get('/members/profile')->assertOk();
    }

    public function test_an_empty_current_password_is_refused(): void
    {
        $hash = $this->member->password;

        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['current_password' => '']))
            ->assertSessionHasErrors(['current_password' => 'Enter your password.'], null, 'updatePassword');

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_a_short_new_password_and_a_mismatch_are_refused_with_the_existing_wording(): void
    {
        $hash = $this->member->password;

        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['password' => 'short', 'password_confirmation' => 'short']))
            ->assertSessionHasErrors(['password' => 'Choose a password of at least eight characters.'], null, 'updatePassword');
        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['password_confirmation' => 'something-else-2026']))
            ->assertSessionHasErrors(['password' => 'The two passwords differ.'], null, 'updatePassword');
        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['password' => '', 'password_confirmation' => '']))
            ->assertSessionHasErrors(['password' => 'Choose a password of at least eight characters.'], null, 'updatePassword');

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_array_input_is_refused_with_our_wording(): void
    {
        $hash = $this->member->password;

        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['password' => ['a', 'b'], 'password_confirmation' => ['a', 'b']]))
            ->assertSessionHasErrors(['password' => 'Choose a password of at least eight characters.'], null, 'updatePassword');
        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['current_password' => [self::OLD]]))
            ->assertSessionHasErrors(['current_password' => 'Enter your password.'], null, 'updatePassword');

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_the_passwords_are_never_kept_in_the_session(): void
    {
        $this->actingAs($this->member)->put('/members/profile/password', $this->form(['current_password' => 'wrong-wrong-2026']))
            ->assertSessionHasErrors('current_password', null, 'updatePassword');

        foreach (['current_password', 'password', 'password_confirmation'] as $field) {
            $this->assertNull(session()->getOldInput($field));
        }
        $this->assertStringNotContainsString(self::NEW, json_encode(session()->all()));
    }

    public function test_a_second_session_becomes_a_guest_after_a_change_and_the_own_session_stays(): void
    {
        $b = $this->deviceB();

        // Device A signs in too (the same test session from here on) and changes the password.
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->post('/members/sign-in', ['email' => $this->member->email, 'password' => self::OLD])->assertRedirect();
        $this->get('/members')->assertOk();
        $before = session()->getId();
        $this->put('/members/profile/password', $this->form())->assertRedirect(route('members.profile'));

        // The own session gets a new id and stays signed in.
        $this->assertNotSame($before, session()->getId());
        $this->app['auth']->forgetGuards();
        $this->get('/members/profile')->assertOk();

        // Device B is a guest at its next click.
        $this->backToDeviceB($b);
        $this->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_other_session_rows_are_deleted_and_the_own_and_other_members_rows_stay(): void
    {
        config(['session.driver' => 'database']);
        $other = User::factory()->create();
        $row = fn (string $id, ?int $userId) => ['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->getTimestamp()];
        DB::table('sessions')->insert([$row('other-device-1', $this->member->id), $row('other-device-2', $this->member->id), $row('someone-else', $other->id), $row('a-guest', null)]);

        // This device signs in for real, so that the session row is written with the member's id.
        $this->post('/members/sign-in', ['email' => $this->member->email, 'password' => self::OLD])->assertRedirect();
        $this->get('/members')->assertOk();
        $this->put('/members/profile/password', $this->form())->assertRedirect(route('members.profile'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->member->id)->whereIn('id', ['other-device-1', 'other-device-2'])->count());
        // Exactly one row is left for the member: this device's current session.
        $own = DB::table('sessions')->where('user_id', $this->member->id)->pluck('id')->all();
        $this->assertSame([session()->getId()], $own);
        // And this device is still signed in at its next click.
        $this->app['auth']->forgetGuards();
        $this->get('/members/profile')->assertOk();
        $this->assertSame(1, DB::table('sessions')->where('id', 'someone-else')->count());
        $this->assertSame(1, DB::table('sessions')->where('id', 'a-guest')->count());
    }

    public function test_a_change_deletes_an_open_reset_link(): void
    {
        Password::broker()->createToken($this->member);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $this->member->email)->count());

        $this->actingAs($this->member)->put('/members/profile/password', $this->form())->assertRedirect();

        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->member->email)->count());
    }

    public function test_a_change_keeps_two_factor_on(): void
    {
        $admin = User::factory()->withTwoFactor()->create(['password' => Hash::make(self::OLD)]);
        $secret = $admin->two_factor_secret;
        $confirmed = $admin->two_factor_confirmed_at;

        $this->actingAs($admin)->put('/members/profile/password', $this->form())->assertRedirect();

        $admin->refresh();
        $this->assertTrue($admin->hasEnabledTwoFactorAuthentication());
        $this->assertSame($secret, $admin->two_factor_secret);
        $this->assertEquals($confirmed, $admin->two_factor_confirmed_at);
    }

    public function test_the_form_carries_no_member_id_so_no_other_member_changes(): void
    {
        $other = User::factory()->create(['password' => Hash::make('other-members-password')]);
        $otherHash = $other->password;

        $this->actingAs($this->member)->put('/members/profile/password', $this->form([
            'id' => $other->id, 'user_id' => $other->id, 'email' => $other->email,
        ]))->assertRedirect(route('members.profile'));

        $this->assertSame($otherHash, $other->fresh()->password);
        $this->assertTrue(Hash::check(self::NEW, $this->member->fresh()->password));
        $this->assertSame('/members/profile/password', parse_url(route('members.profile.password'), PHP_URL_PATH));
        $this->assertSame([], app('router')->getRoutes()->getByName('members.profile.password')->parameterNames());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $hash = $this->member->password;

        $this->put('/members/profile/password', $this->form())->assertRedirect('/members/sign-in');

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_an_unapproved_account_is_refused(): void
    {
        $this->member->forceFill(['approved_at' => null])->save();
        $hash = $this->member->password;

        $this->actingAs($this->member)->put('/members/profile/password', $this->form())->assertForbidden();

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_fortifys_own_password_address_does_not_exist(): void
    {
        $this->actingAs($this->member)->put('/user/password', $this->form())->assertNotFound();
        $this->assertTrue(Hash::check(self::OLD, $this->member->fresh()->password));
    }

    public function test_five_tries_in_ten_minutes_then_the_message(): void
    {
        $other = User::factory()->create(['password' => Hash::make(self::OLD)]);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->member)->put('/members/profile/password', $this->form(['current_password' => 'wrong-wrong-2026']))
                ->assertSessionHasErrors(['current_password' => 'The password is not right.'], null, 'updatePassword');
        }

        $hash = $this->member->fresh()->password;
        $this->actingAs($this->member)->put('/members/profile/password', $this->form())
            ->assertRedirect(route('members.profile'))
            ->assertSessionHasErrors(['current_password' => 'Too many tries. Please try again in 10 minutes.'], null, 'updatePassword');
        $this->assertSame($hash, $this->member->fresh()->password);

        // Another member is not blocked, and the sign-in counter is untouched.
        // A new browser for the other member: the test session still holds the first member's password hash.
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->actingAs($other)->put('/members/profile/password', $this->form())->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW, $other->fresh()->password));
        $this->assertSame(0, RateLimiter::attempts(FortifyServiceProvider::networkKey(request())));

        $this->travel(11)->minutes();
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->actingAs($this->member)->put('/members/profile/password', $this->form())->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW, $this->member->fresh()->password));
    }
}
