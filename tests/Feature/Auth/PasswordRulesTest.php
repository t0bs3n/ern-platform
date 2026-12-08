<?php

namespace Tests\Feature\Auth;

use App\Mail\PasswordWasReset;
use App\Members\ActivationLink;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\NotPwnedVerifier;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/** At least 12 characters and the leaked-password check, at activation, reset and change (R1-36). */
class PasswordRulesTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'the-old-password-2026';

    private const GOOD = 'a-very-good-password-7';

    private const LEAKED = 'password1234';

    private const ELEVEN = 'abcdefghijk';

    private const LEAK_MESSAGE = 'This password has appeared in a data leak. Choose another one.';

    private const SHORT_MESSAGE = 'Choose a password of at least 12 characters.';

    private function activationMember(): array
    {
        $member = User::factory()->withoutPassword()->unverified()->create(['email' => 'noor@example.test', 'first_name' => 'Noor']);

        return [$member, ActivationLink::for($member)];
    }

    private function resetMember(): array
    {
        $member = User::factory()->create(['email' => 'member@example.test', 'password' => Hash::make(self::OLD)]);

        return [$member, Password::createToken($member)];
    }

    private function activate(string $link, string $password, ?string $confirm = null)
    {
        return $this->post($link, ['password' => $password, 'password_confirmation' => $confirm ?? $password]);
    }

    private function reset(User $member, string $token, string $password, ?string $confirm = null)
    {
        return $this->post('/members/reset-password', [
            'token' => $token, 'email' => $member->email,
            'password' => $password, 'password_confirmation' => $confirm ?? $password,
        ]);
    }

    private function change(User $member, string $password, ?string $confirm = null)
    {
        return $this->actingAs($member)->put('/members/profile/password', [
            'current_password' => self::OLD, 'password' => $password, 'password_confirmation' => $confirm ?? $password,
        ]);
    }

    private function changeMember(): User
    {
        return User::factory()->create(['password' => Hash::make(self::OLD)]);
    }

    public function test_activation_refuses_11_characters_and_sends_nothing_out(): void
    {
        Mail::fake();
        [$member, $link] = $this->activationMember();

        $this->activate($link, self::ELEVEN)->assertSessionHasErrors(['password' => self::SHORT_MESSAGE]);

        $this->assertNull($member->fresh()->password);
        Http::assertNothingSent();
    }

    public function test_reset_refuses_11_characters_and_sends_nothing_out(): void
    {
        Mail::fake();
        [$member, $token] = $this->resetMember();

        $this->reset($member, $token, self::ELEVEN)->assertSessionHasErrors(['password' => self::SHORT_MESSAGE]);

        $this->assertTrue(Hash::check(self::OLD, $member->fresh()->password));
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_change_refuses_11_characters_and_sends_nothing_out(): void
    {
        $member = $this->changeMember();

        $this->change($member, self::ELEVEN)->assertSessionHasErrors(['password' => self::SHORT_MESSAGE], null, 'updatePassword');

        $this->assertTrue(Hash::check(self::OLD, $member->fresh()->password));
        Http::assertNothingSent();
    }

    public function test_12_characters_are_accepted_at_activation_reset_and_change(): void
    {
        Mail::fake();
        $twelve = 'abcdefghijkl';

        [$one, $link] = $this->activationMember();
        $this->activate($link, $twelve)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($twelve, $one->fresh()->password));

        $this->app['auth']->forgetGuards();
        session()->flush();
        [$two, $token] = $this->resetMember();
        $this->reset($two, $token, $twelve)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($twelve, $two->fresh()->password));

        $three = $this->changeMember();
        $this->change($three, $twelve)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($twelve, $three->fresh()->password));
    }

    public function test_different_repeat_is_refused_without_outside_request(): void
    {
        Mail::fake();
        [, $link] = $this->activationMember();
        $this->activate($link, self::GOOD, 'another-good-password-8')->assertSessionHasErrors(['password' => 'The two passwords differ.']);

        [$member, $token] = $this->resetMember();
        $this->reset($member, $token, self::GOOD, 'another-good-password-8')->assertSessionHasErrors(['password' => 'The two passwords differ.']);

        $this->change($this->changeMember(), self::GOOD, 'another-good-password-8')
            ->assertSessionHasErrors(['password' => 'The two passwords differ.'], null, 'updatePassword');

        Http::assertNothingSent();
    }

    public function test_leaked_password_is_refused_at_activation(): void
    {
        $this->leakedPasswords = [self::LEAKED];
        [$member, $link] = $this->activationMember();

        $this->activate($link, self::LEAKED)->assertSessionHasErrors(['password' => self::LEAK_MESSAGE]);

        $this->assertNull($member->fresh()->password);
        $this->assertGuest();
        Http::assertSentCount(1);
    }

    public function test_leaked_password_is_refused_at_reset(): void
    {
        Mail::fake();
        $this->leakedPasswords = [self::LEAKED];
        [$member, $token] = $this->resetMember();

        $this->reset($member, $token, self::LEAKED)->assertSessionHasErrors(['password' => self::LEAK_MESSAGE]);

        $this->assertTrue(Hash::check(self::OLD, $member->fresh()->password));
        Mail::assertNothingSent();

        // The link still works for a good password.
        $this->reset($member, $token, self::GOOD)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::GOOD, $member->fresh()->password));
    }

    public function test_leaked_password_is_refused_at_change(): void
    {
        $this->leakedPasswords = [self::LEAKED];
        $member = $this->changeMember();

        $this->change($member, self::LEAKED)->assertSessionHasErrors(['password' => self::LEAK_MESSAGE], null, 'updatePassword');

        $this->assertTrue(Hash::check(self::OLD, $member->fresh()->password));
    }

    public function test_only_first_five_hash_characters_leave_the_server(): void
    {
        $member = $this->changeMember();

        $this->change($member, self::GOOD)->assertSessionHasNoErrors();

        $hash = strtoupper(sha1(self::GOOD));
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($hash) {
            $everything = $request->url().json_encode($request->headers()).$request->body();

            return $request->method() === 'GET'
                && str_ends_with($request->url(), '/range/'.substr($hash, 0, 5))
                && $request->hasHeader('Add-Padding', 'true')
                && ! str_contains($everything, substr($hash, 5))
                && ! str_contains(strtoupper($everything), substr($hash, 0, 6))
                && ! str_contains($everything, self::GOOD);
        });
    }

    public function test_unreachable_service_lets_a_good_password_through(): void
    {
        Mail::fake();
        Exceptions::fake();
        $this->leakCheckFailure = 'connection';

        [$one, $link] = $this->activationMember();
        $this->activate($link, self::GOOD)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::GOOD, $one->fresh()->password));

        $this->app['auth']->forgetGuards();
        session()->flush();
        [$two, $token] = $this->resetMember();
        $this->reset($two, $token, self::GOOD)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::GOOD, $two->fresh()->password));

        $three = $this->changeMember();
        $this->change($three, self::GOOD)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::GOOD, $three->fresh()->password));
    }

    public function test_error_answer_lets_a_good_password_through(): void
    {
        $this->leakCheckFailure = '503';
        $member = $this->changeMember();

        $this->change($member, self::GOOD)->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::GOOD, $member->fresh()->password));
        Http::assertSentCount(1);
    }

    public function test_failed_check_is_reported_without_the_password(): void
    {
        Exceptions::fake();
        $this->leakCheckFailure = 'connection';
        $member = $this->changeMember();

        $this->change($member, self::GOOD)->assertSessionHasNoErrors();

        Exceptions::assertReported(ConnectionException::class);
        Exceptions::assertReported(fn (ConnectionException $e) => ! str_contains($e->getMessage(), self::GOOD)
            && ! str_contains(strtoupper($e->getMessage()), substr(strtoupper(sha1(self::GOOD)), 5)));
    }

    public function test_leak_check_timeout_is_five_seconds(): void
    {
        $verifier = $this->app->make(UncompromisedVerifier::class);

        $this->assertInstanceOf(NotPwnedVerifier::class, $verifier);
        $timeout = new ReflectionProperty(NotPwnedVerifier::class, 'timeout');
        $this->assertSame(5, $timeout->getValue($verifier));
    }

    public function test_sign_in_with_an_existing_short_password_still_works_and_sends_nothing_out(): void
    {
        $member = User::factory()->create(['email' => 'old@example.test']);

        $this->post('/members/sign-in', ['email' => 'old@example.test', 'password' => 'password'])->assertRedirect('/members');

        $this->assertAuthenticatedAs($member);
        Http::assertNothingSent();
    }

    public function test_reset_sends_the_fixed_email_to_the_account(): void
    {
        Mail::fake();
        [$member, $token] = $this->resetMember();

        $this->reset($member, $token, self::GOOD)->assertSessionHasNoErrors();

        Mail::assertSent(PasswordWasReset::class, 1);
        Mail::assertSent(PasswordWasReset::class, fn (PasswordWasReset $mail) => $mail->hasTo('member@example.test')
            && $mail->envelope()->subject === 'A new password was set for your account');
    }

    public function test_reset_email_contains_nothing_typed(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-07 14:05:09');
        [$member, $token] = $this->resetMember();

        $this->reset($member, $token, self::GOOD)->assertSessionHasNoErrors();

        Mail::assertSent(PasswordWasReset::class, function (PasswordWasReset $mail) use ($token) {
            $hash = strtoupper(sha1(self::GOOD));
            $bodies = [$mail->render(), view('mail.password-was-reset-text', ['member' => $mail->member, 'at' => $mail->at])->render()];
            foreach ($bodies as $body) {
                $this->assertStringContainsString('7 December 2026 at 14:05 UTC', $body);
                $this->assertStringContainsString('If this was not you, write to board@esportsresearch.net.', $body);
                foreach ([self::GOOD, $token, 'http', $hash, substr($hash, 0, 6)] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, strtoupper($forbidden) === $forbidden ? strtoupper($body) : $body);
                }
            }

            return true;
        });
    }

    public function test_reset_succeeds_when_the_email_cannot_be_sent(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));
        Log::spy();
        [$member, $token] = $this->resetMember();

        $this->reset($member, $token, self::GOOD)->assertRedirect('/members/sign-in');

        $this->assertTrue(Hash::check(self::GOOD, $member->fresh()->password));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'The notice about a new password could not be sent.'
            && $context === ['member' => $member->id, 'error' => RuntimeException::class]);
    }

    public function test_activation_and_change_send_no_reset_email(): void
    {
        Mail::fake();
        [, $link] = $this->activationMember();
        $this->activate($link, self::GOOD)->assertSessionHasNoErrors();
        $this->change($this->changeMember(), self::GOOD)->assertSessionHasNoErrors();

        Mail::assertNotSent(PasswordWasReset::class);
    }

    public function test_help_text_says_at_least_12_characters(): void
    {
        [$member, $token] = $this->resetMember();
        [, $link] = $this->activationMember();

        $this->get($link)->assertSee('At least 12 characters.')->assertDontSee('At least eight');
        $this->get('/members/reset-password/'.$token.'?email='.$member->email)->assertSee('At least 12 characters.')->assertDontSee('At least eight');
        $this->actingAs($member)->get('/members/profile')->assertSee('At least 12 characters.')->assertDontSee('At least eight');
    }

    public function test_wrong_current_password_sends_nothing_out(): void
    {
        $member = $this->changeMember();

        $this->actingAs($member)->put('/members/profile/password', [
            'current_password' => 'not-the-old-password', 'password' => self::GOOD, 'password_confirmation' => self::GOOD,
        ])->assertSessionHasErrors(['current_password' => 'The password is not right.'], null, 'updatePassword');

        $this->assertTrue(Hash::check(self::OLD, $member->fresh()->password));
        Http::assertNothingSent();
    }

    public function test_guest_cannot_change_password_and_nothing_is_sent_out(): void
    {
        $this->put('/members/profile/password', ['current_password' => self::OLD, 'password' => self::GOOD, 'password_confirmation' => self::GOOD])
            ->assertRedirect('/members/sign-in');

        Http::assertNothingSent();
    }

    public function test_unapproved_account_cannot_change_password_and_nothing_is_sent_out(): void
    {
        $member = User::factory()->unapproved()->create(['password' => Hash::make(self::OLD)]);

        $this->change($member, self::GOOD)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_signed_in_member_is_sent_away_from_activation(): void
    {
        [, $link] = $this->activationMember();

        $this->actingAs(User::factory()->create())->post($link, ['password' => self::GOOD, 'password_confirmation' => self::GOOD])
            ->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_reset_with_invalid_token_makes_no_outside_request(): void
    {
        [$member] = $this->resetMember();

        $this->reset($member, 'not-a-real-token', self::GOOD)->assertSessionHasErrors('email');

        Http::assertNothingSent();
    }

    public function test_activation_with_bad_signature_makes_no_outside_request(): void
    {
        [, $link] = $this->activationMember();

        $this->activate($link.'x', self::GOOD);

        $this->assertGuest();
        Http::assertNothingSent();
    }
}
