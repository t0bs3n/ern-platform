<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Database\Factories\UserFactory;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R1-29: the code at sign-in, recovery codes, and the limits on wrong codes (SEC-08). */
class TwoFactorChallengeTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG = 'The code is not right. Try the newest code from your app.';

    private function member(array $attributes = []): User
    {
        return User::factory()->withTwoFactor()->create(['email' => 'carla@example.test'] + $attributes);
    }

    /** Types the e-mail address and the password: the next page is the code form. */
    private function signInWithPassword(string $email = 'carla@example.test'): static
    {
        $this->post('/members/sign-in', ['email' => $email, 'password' => 'password'])->assertRedirect('/members/two-factor-challenge');

        return $this;
    }

    private function code(): string
    {
        return UserFactory::currentCode();
    }

    public function test_sign_in_asks_for_the_code_when_two_factor_is_on(): void
    {
        $this->member();

        $this->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'password'])
            ->assertRedirect('/members/two-factor-challenge');
        $this->assertGuest();

        $this->get('/members/two-factor-challenge')->assertOk()
            ->assertSee('Two-factor sign-in')
            ->assertSee('Open your authenticator app and enter the six-digit code for ERN.')
            ->assertSee('Use a recovery code instead')
            ->assertSee('Back to sign-in')
            ->assertSee('autocomplete="one-time-code"', false)
            ->assertDontSee('name="recovery_code"', false);
    }

    public function test_sign_in_without_two_factor_works_as_before(): void
    {
        $user = User::factory()->create(['email' => 'plain@example.test']);

        $this->post('/members/sign-in', ['email' => 'plain@example.test', 'password' => 'password'])->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_right_code_signs_in_and_regenerates_the_session(): void
    {
        $user = $this->member();
        $this->signInWithPassword();
        $before = session()->getId();

        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($before, session()->getId());
        $this->get('/members')->assertOk();
    }

    public function test_an_admin_signs_in_with_the_code_and_lands_without_a_redirect_to_setup(): void
    {
        User::factory()->withRoles(Role::Admin)->create(['email' => 'carla@example.test']);
        $this->signInWithPassword();
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');

        $this->get('/admin')->assertOk();
    }

    public function test_a_wrong_code_is_refused_with_its_message(): void
    {
        $this->member();
        $this->signInWithPassword();

        $this->from('/members/two-factor-challenge')->post('/members/two-factor-challenge', ['code' => '000000'])
            ->assertRedirect('/members/two-factor-challenge')
            ->assertSessionHasErrors(['code' => self::WRONG]);
        $this->assertGuest();

        $this->post('/members/two-factor-challenge', [])->assertSessionHasErrors(['code' => self::WRONG]);
        $this->assertGuest();
    }

    public function test_wrong_codes_are_limited_five_a_minute(): void
    {
        $user = $this->member();
        $this->signInWithPassword();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/members/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors(['code' => self::WRONG]);
        }

        // The sixth answer is the limit, and the right code is not even checked.
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])
            ->assertRedirect('/members/two-factor-challenge')
            ->assertSessionHasErrors(['code' => 'Too many wrong codes. Please try again in 1 minute.']);
        $this->assertGuest();

        $this->travel(61)->seconds();
        // A new sign-in in the same session is needed after the pause only if the challenge expired: it did not.
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_codes_are_limited_fifty_a_day(): void
    {
        $this->member();
        $this->signInWithPassword();

        // Ten minutes between each five: the minute limit never trips, the daily one does.
        $answer = null;
        for ($round = 0; $round < 11; $round++) {
            for ($i = 0; $i < 5; $i++) {
                $answer = $this->post('/members/two-factor-challenge', ['code' => '000000']);
            }
            $this->travel(61)->seconds();
            // The challenge is only valid for ten minutes: renew it by typing the password again.
            $this->flushSession();
            $this->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'password']);
        }

        $answer = $this->post('/members/two-factor-challenge', ['code' => '000000']);
        $answer->assertSessionHasErrors('code');
        $message = session('errors')->first('code');
        $this->assertMatchesRegularExpression('/^Too many wrong codes\. Please try again in \d+ hours\.$/', $message);
    }

    public function test_one_accounts_limit_does_not_block_another(): void
    {
        $this->member();
        User::factory()->withTwoFactor()->create(['email' => 'dora@example.test']);

        $this->signInWithPassword();
        for ($i = 0; $i < 6; $i++) {
            $this->post('/members/two-factor-challenge', ['code' => '000000']);
        }
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertSessionHasErrors('code');
        $this->post('/members/sign-out');

        $this->flushSession();
        $this->signInWithPassword('dora@example.test');
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');
    }

    public function test_a_password_reset_clears_the_code_limit(): void
    {
        $user = $this->member();
        $this->signInWithPassword();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/members/two-factor-challenge', ['code' => '000000']);
        }
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])
            ->assertSessionHasErrors(['code' => 'Too many wrong codes. Please try again in 1 minute.']);

        $token = Password::broker()->createToken($user);
        $this->flushSession();
        $this->post('/members/reset-password', [
            'token' => $token, 'email' => 'carla@example.test',
            'password' => 'A-new-long-passphrase-2027', 'password_confirmation' => 'A-new-long-passphrase-2027',
        ])->assertRedirect();

        foreach (FortifyServiceProvider::twoFactorLimitCacheKeys($user->id) as $key) {
            $this->assertSame(0, RateLimiter::attempts($key));
        }

        $this->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'A-new-long-passphrase-2027'])
            ->assertRedirect('/members/two-factor-challenge');
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');
    }

    public function test_a_password_reset_does_not_switch_two_factor_off(): void
    {
        $user = $this->member();
        $token = Password::broker()->createToken($user);

        $this->post('/members/reset-password', [
            'token' => $token, 'email' => 'carla@example.test',
            'password' => 'A-new-long-passphrase-2027', 'password_confirmation' => 'A-new-long-passphrase-2027',
        ])->assertRedirect();

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_recovery_code_works_once(): void
    {
        $user = $this->member();
        $code = UserFactory::TEST_RECOVERY_CODES[0];

        $this->signInWithPassword();
        $this->post('/members/two-factor-challenge', ['recovery_code' => $code])->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains($code, $user->fresh()->recoveryCodes());
        $this->assertCount(8, $user->fresh()->recoveryCodes());

        $this->post('/members/sign-out');
        $this->flushSession();
        $this->signInWithPassword();
        $this->from('/members/two-factor-challenge?recovery=1')->post('/members/two-factor-challenge', ['recovery_code' => $code])
            ->assertRedirect('/members/two-factor-challenge?recovery=1')
            ->assertSessionHasErrors(['recovery_code' => 'This recovery code is not right or was used before.']);
        $this->assertGuest();

        // Another code of the same set still works.
        $this->post('/members/two-factor-challenge', ['recovery_code' => UserFactory::TEST_RECOVERY_CODES[1]])->assertRedirect('/members');
    }

    public function test_use_a_recovery_code_instead_shows_the_recovery_field_without_scripts(): void
    {
        $this->member();
        $this->signInWithPassword();

        $html = $this->get('/members/two-factor-challenge?recovery=1')->assertOk()
            ->assertSee('Recovery code')
            ->assertSee('Each recovery code works once.')
            ->assertSee('name="recovery_code"', false)
            ->assertSee('Use a code from the app instead')
            ->assertDontSee('Use a recovery code instead')
            ->assertDontSee('name="code"', false)
            ->getContent();
        // The only script is the one every page loads: the view adds none.
        $this->assertSame(substr_count($this->get('/members/sign-in')->getContent(), '<script'), substr_count($html, '<script'));
        $this->get('/members/two-factor-challenge')->assertSee('href="'.url('/members/two-factor-challenge?recovery=1').'"', false);
    }

    public function test_a_wrong_recovery_code_is_refused_with_its_message_and_shows_the_recovery_field_again(): void
    {
        $this->member();
        $this->signInWithPassword();

        $this->post('/members/two-factor-challenge', ['recovery_code' => 'nope'])
            ->assertRedirect('/members/two-factor-challenge?recovery=1')
            ->assertSessionHasErrors(['recovery_code' => 'This recovery code is not right or was used before.']);
    }

    public function test_the_challenge_page_without_a_pending_sign_in_goes_to_sign_in(): void
    {
        $this->get('/members/two-factor-challenge')->assertRedirect('/members/sign-in');

        $this->post('/members/two-factor-challenge', ['code' => $this->code()])
            ->assertRedirect('/members/sign-in')
            ->assertSessionHas('status', 'The sign-in took too long. Please sign in again.');
        $this->assertGuest();
    }

    public function test_a_challenge_older_than_ten_minutes_is_dropped(): void
    {
        $this->member();
        $this->signInWithPassword();

        $this->travel(9)->minutes();
        $this->get('/members/two-factor-challenge')->assertOk();

        $this->travel(2)->minutes();
        $this->post('/members/two-factor-challenge', ['code' => $this->code()])
            ->assertRedirect('/members/sign-in')
            ->assertSessionHas('status', 'The sign-in took too long. Please sign in again.');
        $this->assertGuest();
        $this->assertNull(session('login.id'));
        $this->get('/members/two-factor-challenge')->assertRedirect('/members/sign-in');
    }

    /** R1-79: the very case the admin's button is for: the member waits on the code page while it is pressed. */
    public function test_two_factor_removed_or_the_account_gone_during_the_challenge_leads_to_the_sign_in(): void
    {
        $user = $this->member();
        foreach ([['code' => '123456'], ['recovery_code' => 'nope'], null] as $sent) {
            $user->forceFill(['two_factor_secret' => encrypt('ABCDEFGHABCDEFGH'), 'two_factor_confirmed_at' => now()])->save();
            $this->signInWithPassword();
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

            $answer = $sent === null ? $this->get('/members/two-factor-challenge') : $this->post('/members/two-factor-challenge', $sent);
            $answer->assertRedirect('/members/sign-in')->assertSessionHas('status', 'Please sign in again.');
            $this->assertGuest();
            $this->assertNull(session('login.id'));
        }
    }

    public function test_a_signed_in_member_cannot_open_the_challenge(): void
    {
        $user = $this->member();

        $this->actingAs($user)->get('/members/two-factor-challenge')->assertRedirect('/members');
        $this->actingAs($user)->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');
    }

    public function test_a_wrong_password_never_reaches_the_challenge_and_counts_for_the_network_limit(): void
    {
        $this->member();
        $key = FortifyServiceProvider::networkKey(request()->duplicate(server: ['REMOTE_ADDR' => '127.0.0.1']));

        $this->from('/members/sign-in')->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'wrong-password'])
            ->assertRedirect('/members/sign-in')
            ->assertSessionHasErrors(['email' => 'The e-mail address or the password is not right.']);

        $this->assertSame(1, RateLimiter::attempts($key));
        $this->assertNull(session('login.id'));
        $this->assertGuest();
    }

    public function test_wrong_codes_never_count_as_wrong_passwords(): void
    {
        $this->member();
        $key = FortifyServiceProvider::networkKey(request()->duplicate(server: ['REMOTE_ADDR' => '127.0.0.1']));
        $this->signInWithPassword();

        for ($i = 0; $i < 3; $i++) {
            $this->post('/members/two-factor-challenge', ['code' => '000000']);
        }

        $this->assertSame(0, RateLimiter::attempts($key));
    }

    public function test_the_challenge_never_remembers_the_member(): void
    {
        $this->member();

        $this->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'password', 'remember' => '1'])
            ->assertRedirect('/members/two-factor-challenge');
        $this->assertFalse((bool) session('login.remember'));

        $response = $this->post('/members/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/members');
        $this->assertNull($response->getCookie('remember_web_'.sha1(SessionGuard::class)));
        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_web', $cookie->getName());
        }
    }

    public function test_an_unconfirmed_setup_does_not_ask_for_a_code_at_sign_in(): void
    {
        $user = User::factory()->withTwoFactor()->create(['email' => 'carla@example.test', 'two_factor_confirmed_at' => null]);

        $this->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'password'])->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_used_app_code_cannot_be_used_twice(): void
    {
        $user = $this->member();
        $code = $this->code();

        $this->signInWithPassword();
        $this->post('/members/two-factor-challenge', ['code' => $code])->assertRedirect('/members');
        $this->post('/members/sign-out');
        $this->flushSession();

        $this->signInWithPassword();
        $this->post('/members/two-factor-challenge', ['code' => $code])->assertSessionHasErrors(['code' => self::WRONG]);
        $this->assertGuest();
        $this->assertNotNull($user);
    }

    public function test_an_unapproved_member_never_reaches_the_challenge(): void
    {
        User::factory()->withTwoFactor()->unapproved()->create(['email' => 'carla@example.test']);

        $this->from('/members/sign-in')->post('/members/sign-in', ['email' => 'carla@example.test', 'password' => 'password'])
            ->assertRedirect('/members/sign-in');
        $this->assertNull(session('login.id'));
    }

    public function test_the_limit_key_uses_the_account_and_never_a_plain_address(): void
    {
        $guest = Request::create('/members/two-factor-challenge', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $this->assertStringStartsWith('net|', FortifyServiceProvider::twoFactorLimitKey($guest));
        $this->assertStringNotContainsString('203.0.113.9', FortifyServiceProvider::twoFactorLimitKey($guest));

        $user = $this->member();
        $this->signInWithPassword();
        $this->get('/members/two-factor-challenge');
        $request = Request::create('/members/two-factor-challenge', 'POST');
        $request->setLaravelSession(session()->driver());
        $this->assertSame('user|'.$user->id, FortifyServiceProvider::twoFactorLimitKey($request));
    }
}
