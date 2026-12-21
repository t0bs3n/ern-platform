<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** R1-56: a session that was opened with the password alone does not survive the setup of two-factor sign-in elsewhere. */
class TwoFactorOtherSessionsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'the-password-2026';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Real rows in the session table, one per browser.
        config(['session.driver' => 'database']);
        $this->admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['password' => Hash::make(self::PASSWORD)]);
    }

    /** A browser holds only its session cookie. */
    private function browser(?string $session): static
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('session');
        // The middleware is kept between requests and would go on with the session of the last browser.
        $this->app->forgetInstance(StartSession::class);
        $this->defaultCookies = $this->unencryptedCookies = [];

        return $session === null ? $this : $this->withCookie(config('session.cookie'), $session);
    }

    private function sessionOf(TestResponse $response): string
    {
        return $response->getCookie(config('session.cookie'))->getValue();
    }

    private function signIn(): string
    {
        return $this->sessionOf($this->browser(null)->post('/members/sign-in', ['email' => $this->admin->email, 'password' => self::PASSWORD])->assertRedirect());
    }

    public function test_a_password_only_session_is_ended_when_two_factor_is_confirmed_in_another_browser(): void
    {
        $attacker = $this->signIn();
        $owner = $this->signIn();
        $this->browser($attacker)->get('/admin')->assertRedirect('/members/two-factor');

        $this->browser($owner)->post('/members/two-factor')->assertRedirect('/members/two-factor');
        $code = app(Google2FA::class)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($this->admin->fresh()->two_factor_secret));
        $response = $this->browser($owner)->post('/members/two-factor/confirm', ['code' => $code])->assertRedirect('/members/two-factor/recovery-codes');
        $after = $this->sessionOf($response);
        $this->assertSame([$after], DB::table('sessions')->pluck('id')->all());

        $this->browser($attacker)->get('/admin')->assertRedirect('/members/sign-in');
        $this->browser($owner)->get('/admin')->assertRedirect('/members/sign-in');
        // The browser that did the setup goes on, with its new session.
        $this->browser($after)->get('/members/two-factor/recovery-codes')->assertOk();
        $this->browser($after)->get('/admin')->assertOk();
    }

    public function test_a_wrong_code_ends_no_session(): void
    {
        $other = $this->signIn();
        $owner = $this->signIn();
        $this->browser($owner)->post('/members/two-factor')->assertRedirect();
        $this->browser($owner)->post('/members/two-factor/confirm', ['code' => '000000'])->assertRedirect();
        $this->assertFalse($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(2, DB::table('sessions')->where('user_id', $this->admin->id)->count());

        $this->browser($other)->get('/members/two-factor')->assertOk();
    }

    public function test_the_key_of_a_setup_shows_only_in_the_session_that_started_it(): void
    {
        $attacker = $this->signIn();
        $owner = $this->signIn();
        $this->browser($owner)->post('/members/two-factor')->assertRedirect();
        $secret = Fortify::currentEncrypter()->decrypt($this->admin->fresh()->two_factor_secret);
        $shown = trim(chunk_split($secret, 4, ' '));

        $this->browser($owner)->get('/members/two-factor')->assertOk()->assertSee($shown);
        $this->browser($attacker)->get('/members/two-factor')->assertOk()->assertDontSee($shown)->assertDontSee('QR code for your authenticator app')->assertSee('Set up two-factor sign-in');
        // Not even with the right code.
        $this->browser($attacker)->post('/members/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertRedirect('/members/two-factor');
        $this->assertFalse($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_setup_started_elsewhere_replaces_the_key_and_ends_the_first_setup(): void
    {
        $attacker = $this->signIn();
        $owner = $this->signIn();
        $this->browser($attacker)->post('/members/two-factor')->assertRedirect();
        $known = Fortify::currentEncrypter()->decrypt($this->admin->fresh()->two_factor_secret);

        $this->browser($owner)->post('/members/two-factor')->assertRedirect();
        $this->assertNotSame($known, Fortify::currentEncrypter()->decrypt($this->admin->fresh()->two_factor_secret));
        $this->browser($attacker)->get('/members/two-factor')->assertOk()->assertDontSee('QR code for your authenticator app');
    }
}
