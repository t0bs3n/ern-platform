<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** R1-29: setting up, confirming, recovery codes, new codes and switching off (SEC-08). */
class TwoFactorSetupTest extends TestCase
{
    use RefreshDatabase;

    /** The key of a started setup, as the member's app would hold it. */
    private function secretOf(User $user): string
    {
        return Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret);
    }

    private function codeFor(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }

    private function freshCheck(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function staleCheck(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function guestRoutes(): array
    {
        return [
            'show' => ['get', '/members/two-factor'],
            'enable' => ['post', '/members/two-factor'],
            'confirm' => ['post', '/members/two-factor/confirm'],
            'codes' => ['get', '/members/two-factor/recovery-codes'],
            'new codes' => ['post', '/members/two-factor/recovery-codes'],
            'switch off' => ['delete', '/members/two-factor'],
        ];
    }

    /** @dataProvider guestRoutes */
    #[DataProvider('guestRoutes')]
    public function test_a_guest_is_sent_to_sign_in_from_every_two_factor_setup_route(string $method, string $path): void
    {
        $this->$method($path)->assertRedirect('/members/sign-in');
    }

    private function switchOn(User $user): void
    {
        $this->actingAs($user)->post('/members/two-factor')->assertRedirect('/members/two-factor');
        $page = $this->actingAs($user)->get('/members/two-factor')->assertOk()
            ->assertSee('1. Scan this code with your authenticator app.')
            ->assertSee('Or type this key into the app:')
            ->assertSee('2. Enter the six-digit code that the app shows.')
            ->assertSee('<svg', false)
            ->assertSee('aria-label="QR code for your authenticator app"', false);
        $secret = $this->secretOf($user);
        $page->assertSee(trim(chunk_split($secret, 4, ' ')));

        $this->actingAs($user)->post('/members/two-factor/confirm', ['code' => $this->codeFor($secret)])
            ->assertRedirect('/members/two-factor/recovery-codes');
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_plain_member_can_switch_it_on(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members/two-factor')->assertOk()
            ->assertSee('Set up two-factor sign-in')
            ->assertDontSee('Admins must use two-factor sign-in')
            ->assertSee('Back to My details');

        $this->switchOn($member);

        $page = $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertOk()
            ->assertSee('Your recovery codes')
            ->assertSee('Keep these codes somewhere safe. Each one works once.')
            ->assertSee('I have kept my codes');
        foreach ($member->fresh()->recoveryCodes() as $code) {
            $page->assertSee($code);
        }
        $this->assertCount(8, $member->fresh()->recoveryCodes());
    }

    public function test_a_lecture_team_member_can_switch_it_on(): void
    {
        $member = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->switchOn($member);
    }

    public function test_the_page_works_without_scripts(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');

        // The only script on these pages is the one every page of the site loads: the views add none.
        $site = substr_count($this->actingAs($member)->get('/members')->getContent(), '<script');
        foreach (['/members/two-factor', '/members/profile'] as $path) {
            $html = $this->actingAs($member)->get($path)->assertOk()->getContent();
            $this->assertSame($site, substr_count($html, '<script'), $path);
        }
        $this->actingAs($member)->get('/members/two-factor')
            ->assertSee('method="POST" action="'.url('/members/two-factor/confirm').'"', false)
            ->assertSee('Start again');
    }

    public function test_a_wrong_code_does_not_confirm(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');

        $this->actingAs($member)->from('/members/two-factor')->post('/members/two-factor/confirm', ['code' => '123456'])
            ->assertRedirect('/members/two-factor')
            ->assertSessionHasErrors(['code' => 'The code is not right. Check that the time on your phone is set automatically, then try the newest code.']);

        $this->assertNull($member->fresh()->two_factor_confirmed_at);
    }

    public function test_an_empty_code_is_refused_with_its_message(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');

        $this->actingAs($member)->from('/members/two-factor')->post('/members/two-factor/confirm', ['code' => '  '])
            ->assertSessionHasErrors(['code' => 'Enter the six-digit code from the app.']);
        $this->actingAs($member)->from('/members/two-factor')->post('/members/two-factor/confirm', ['code' => ['x']])
            ->assertSessionHasErrors(['code' => 'Enter the six-digit code from the app.']);
        $this->assertNull($member->fresh()->two_factor_confirmed_at);
    }

    public function test_a_code_with_spaces_is_accepted(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');
        $code = $this->codeFor($this->secretOf($member));

        $this->actingAs($member)->post('/members/two-factor/confirm', ['code' => substr($code, 0, 3).' '.substr($code, 3)])
            ->assertRedirect('/members/two-factor/recovery-codes');
    }

    public function test_confirming_is_limited_to_five_tries_in_ten_minutes(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');
        RateLimiter::clear(md5('two-factor-setup'.'two-factor-setup|'.$member->id));

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($member)->from('/members/two-factor')->post('/members/two-factor/confirm', ['code' => '000000'])
                ->assertSessionHasErrors(['code' => 'The code is not right. Check that the time on your phone is set automatically, then try the newest code.']);
        }

        // The sixth try is not even checked: the right code is refused too.
        $this->actingAs($member)->from('/members/two-factor')
            ->post('/members/two-factor/confirm', ['code' => $this->codeFor($this->secretOf($member))])
            ->assertRedirect('/members/two-factor')
            ->assertSessionHasErrors(['code' => 'Too many tries. Please try again in 10 minutes.']);
        $this->assertNull($member->fresh()->two_factor_confirmed_at);

        $this->travel(11)->minutes();
        $this->actingAs($member)->post('/members/two-factor/confirm', ['code' => $this->codeFor($this->secretOf($member))])
            ->assertRedirect('/members/two-factor/recovery-codes');
    }

    public function test_start_again_makes_a_new_key(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/two-factor');
        $first = $this->secretOf($member);
        $firstCodes = $member->fresh()->recoveryCodes();

        $this->actingAs($member)->post('/members/two-factor')->assertRedirect('/members/two-factor');

        $this->assertNotSame($first, $this->secretOf($member));
        $this->assertNotSame($firstCodes, $member->fresh()->recoveryCodes());
    }

    public function test_the_key_is_not_shown_once_confirmed(): void
    {
        $member = User::factory()->create();
        $this->switchOn($member);
        $secret = $this->secretOf($member);

        $this->actingAs($member)->get('/members/two-factor')->assertOk()
            ->assertSee('Two-factor sign-in has been on since '.now()->format('j F Y').'.')
            ->assertDontSee($secret)
            ->assertDontSee('aria-label="QR code for your authenticator app"', false)
            ->assertDontSee('Or type this key into the app:');

        // A confirmed setup is not started again by a stray press, and the key stays the same.
        $this->actingAs($member)->post('/members/two-factor')->assertRedirect('/members/two-factor')
            ->assertSessionHas('status', 'Two-factor sign-in is on.');
        $this->assertSame($secret, $this->secretOf($member));
    }

    public function test_recovery_codes_are_shown_once(): void
    {
        $member = User::factory()->create();
        $this->switchOn($member);

        $page = $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertOk();
        foreach ($member->fresh()->recoveryCodes() as $code) {
            $page->assertSee($code);
        }

        $this->actingAs($member)->get('/members/two-factor/recovery-codes')
            ->assertRedirect('/members/two-factor')
            ->assertSessionHas('status', 'Recovery codes are shown only once. Make new ones if you have lost them.');
    }

    public function test_recovery_codes_cannot_be_opened_without_a_fresh_setup(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertRedirect('/members/two-factor');
    }

    public function test_recovery_codes_never_go_into_the_session(): void
    {
        $member = User::factory()->create();
        $this->switchOn($member);
        $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertOk();

        $session = json_encode(session()->all());
        foreach ($member->fresh()->recoveryCodes() as $code) {
            $this->assertStringNotContainsString($code, $session);
        }
        $this->assertStringNotContainsString($this->secretOf($member), $session);
    }

    public function test_new_recovery_codes_ask_for_the_password_after_15_minutes(): void
    {
        $member = User::factory()->withTwoFactor()->create();
        $old = $member->recoveryCodes();

        $this->staleCheck()->actingAs($member)->post('/members/two-factor/recovery-codes')
            ->assertRedirect('/members/confirm-password');
        $this->assertSame($old, $member->fresh()->recoveryCodes());

        $this->freshCheck()->actingAs($member)->post('/members/two-factor/recovery-codes')
            ->assertRedirect('/members/two-factor/recovery-codes')
            ->assertSessionHas('status', 'New recovery codes are made. The old ones no longer work.');

        $new = $member->fresh()->recoveryCodes();
        $this->assertCount(8, $new);
        $this->assertSame([], array_intersect($old, $new));

        $page = $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertOk();
        foreach ($new as $code) {
            $page->assertSee($code);
        }
        $this->actingAs($member)->get('/members/two-factor/recovery-codes')->assertRedirect('/members/two-factor');
    }

    public function test_switching_off_asks_for_the_password_after_15_minutes(): void
    {
        $member = User::factory()->withTwoFactor()->create();

        $this->staleCheck()->actingAs($member)->delete('/members/two-factor')->assertRedirect('/members/confirm-password');
        $this->assertTrue($member->fresh()->hasEnabledTwoFactorAuthentication());

        $this->freshCheck()->actingAs($member)->delete('/members/two-factor')
            ->assertRedirect('/members/two-factor')
            ->assertSessionHas('status', 'Two-factor sign-in is off.');

        $fresh = $member->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
    }

    public function test_an_admin_who_switches_off_is_sent_to_setup_again(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/members/two-factor')->assertOk()
            ->assertSee('Admins must use two-factor sign-in. After switching it off you set it up again at once, for example on a new phone.');

        $this->freshCheck()->actingAs($admin)->delete('/members/two-factor')->assertRedirect('/members/two-factor');

        $this->actingAs($admin->fresh())->get('/admin')->assertRedirect('/members/two-factor');
        $this->actingAs($admin->fresh())->get('/members/two-factor')->assertOk()->assertSee('Admins must use two-factor sign-in. Set it up now.');
    }

    public function test_an_admin_without_two_factor_cannot_open_switch_off_or_new_codes(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();

        $this->freshCheck()->actingAs($admin)->delete('/members/two-factor')->assertRedirect('/members/two-factor');
        $this->freshCheck()->actingAs($admin)->post('/members/two-factor/recovery-codes')->assertRedirect('/members/two-factor');
        $this->assertNull($admin->fresh()->two_factor_secret);
    }

    public function test_my_details_shows_off_and_on_since_date(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members/profile')->assertOk()
            ->assertSee('Two-factor sign-in')
            ->assertSee('Off. Add a code from an authenticator app to your password when you sign in.')
            ->assertSee('Set up two-factor sign-in');

        // Started but not confirmed counts as off.
        $this->actingAs($member)->post('/members/two-factor');
        $this->actingAs($member)->get('/members/profile')->assertSee('Off. Add a code');

        $member->forceFill(['two_factor_confirmed_at' => '2026-12-01 10:00:00'])->save();
        $this->actingAs($member)->get('/members/profile')->assertOk()
            ->assertSee('On since 1 December 2026.')
            ->assertSee('Manage two-factor sign-in')
            ->assertDontSee('Off. Add a code');
    }

    public function test_download_my_data_holds_the_on_since_time_and_never_the_key_or_codes(): void
    {
        $member = User::factory()->withTwoFactor()->create();
        $member->forceFill(['two_factor_confirmed_at' => '2026-12-01 10:00:00'])->save();

        $response = $this->actingAs($member)->get('/members/profile/data')->assertOk();
        $body = $response->getContent();

        $this->assertSame('2026-12-01T10:00:00+00:00', $response->json('two_factor_sign_in_on_since'));
        $this->assertStringNotContainsString(UserFactory::TEST_TWO_FACTOR_SECRET, $body);
        $this->assertStringNotContainsString('two_factor_secret', $body);
        $this->assertStringNotContainsString('two_factor_recovery_codes', $body);
        foreach (UserFactory::TEST_RECOVERY_CODES as $code) {
            $this->assertStringNotContainsString($code, $body);
        }

        $plain = User::factory()->create();
        $this->assertNull($this->actingAs($plain)->get('/members/profile/data')->json('two_factor_sign_in_on_since'));
    }

    public function test_the_secret_and_codes_are_hidden_from_arrays_and_json(): void
    {
        $member = User::factory()->withTwoFactor()->create();

        $this->assertArrayNotHasKey('two_factor_secret', $member->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $member->toArray());
        $this->assertStringNotContainsString('two_factor_secret', $member->toJson());
        $this->assertStringNotContainsString('two_factor_recovery_codes', $member->toJson());
    }

    public function test_the_two_factor_columns_cannot_be_mass_assigned(): void
    {
        $member = User::factory()->create();
        $member->fill(['two_factor_secret' => 'x', 'two_factor_recovery_codes' => 'y', 'two_factor_confirmed_at' => now()]);

        $this->assertNull($member->two_factor_secret);
        $this->assertNull($member->two_factor_confirmed_at);
    }

    public function test_two_factor_and_two_factor_challenge_are_reserved_member_page_names(): void
    {
        $this->assertContains('two-factor', User::RESERVED_SLUGS);
        $this->assertContains('two-factor-challenge', User::RESERVED_SLUGS);
        $this->assertMatchesRegularExpression('/\Atwo-factor-[a-z0-9]{6}\z/', User::uniqueSlug('Two', 'Factor'));
        $this->assertMatchesRegularExpression('/\Atwo-factor-challenge-[a-z0-9]{6}\z/', User::uniqueSlug('Two', 'Factor Challenge'));

        $member = User::factory()->create();
        $this->actingAs($member)->get('/members/two-factor')->assertOk()->assertSee('Two-factor sign-in');
        $this->actingAs($member)->get('/members/two-factor-challenge')->assertRedirect('/members');
    }

    public function test_the_pages_are_not_stored_by_the_browser(): void
    {
        $member = User::factory()->create();

        $this->assertStringContainsString('no-store', (string) $this->actingAs($member)->get('/members/two-factor')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->get('/members/two-factor-challenge')->headers->get('Cache-Control'));
    }
}
