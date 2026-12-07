<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** "Sign out my other sessions" (R1-30). */
class OtherSessionsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'the-password-2026';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
    }

    private function signIn(): void
    {
        $this->post('/members/sign-in', ['email' => $this->member->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->get('/members')->assertOk();
    }

    public function test_the_right_password_signs_out_the_other_sessions_and_keeps_this_one(): void
    {
        $this->signIn();
        $deviceB = session()->all();

        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->signIn();
        $before = session()->getId();
        $this->post('/members/profile/other-sessions', ['password' => self::PASSWORD])
            ->assertRedirect(route('members.profile'))
            ->assertSessionHas('status', 'Your other sessions are signed out.');

        $this->assertNotSame($before, session()->getId());
        $this->app['auth']->forgetGuards();
        $this->get('/members/profile')->assertOk();

        $this->app['auth']->forgetGuards();
        session()->flush();
        session()->put($deviceB);
        $this->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_password_still_works_afterwards(): void
    {
        $old = $this->member->password;
        $this->actingAs($this->member)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])->assertRedirect();

        $this->assertNotSame($old, $this->member->fresh()->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $this->member->fresh()->password));

        $this->post('/members/sign-out')->assertRedirect();
        $this->post('/members/sign-in', ['email' => $this->member->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_a_wrong_or_empty_password_is_refused_and_nothing_ends(): void
    {
        $this->signIn();
        $deviceB = session()->all();
        $hash = $this->member->fresh()->password;

        $this->app['auth']->forgetGuards();
        $this->post('/members/profile/other-sessions', ['password' => 'not-the-password'])
            ->assertSessionHasErrors(['password' => 'The password is not right.'], null, 'otherSessions');
        $this->post('/members/profile/other-sessions', ['password' => ''])
            ->assertSessionHasErrors(['password' => 'Enter your password.'], null, 'otherSessions');
        $this->post('/members/profile/other-sessions', ['password' => ['x']])
            ->assertSessionHasErrors(['password' => 'Enter your password.'], null, 'otherSessions');
        $this->assertSame($hash, $this->member->fresh()->password);

        $this->app['auth']->forgetGuards();
        session()->flush();
        session()->put($deviceB);
        $this->get('/members')->assertOk();
    }

    public function test_the_other_session_rows_are_deleted(): void
    {
        config(['session.driver' => 'database']);
        $other = User::factory()->create();
        $row = fn (string $id, ?int $userId) => ['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->getTimestamp()];
        DB::table('sessions')->insert([$row('device-b', $this->member->id), $row('someone-else', $other->id), $row('a-guest', null)]);

        $this->signIn();
        $this->post('/members/profile/other-sessions', ['password' => self::PASSWORD])->assertRedirect();

        $this->assertSame(0, DB::table('sessions')->where('id', 'device-b')->count());
        // Exactly one row is left for the member: this device's current session, and it still works.
        $this->assertSame([session()->getId()], DB::table('sessions')->where('user_id', $this->member->id)->pluck('id')->all());
        $this->app['auth']->forgetGuards();
        $this->get('/members/profile')->assertOk();
        $this->assertSame(1, DB::table('sessions')->where('id', 'someone-else')->count());
        $this->assertSame(1, DB::table('sessions')->where('id', 'a-guest')->count());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $hash = $this->member->password;
        $this->post('/members/profile/other-sessions', ['password' => self::PASSWORD])->assertRedirect('/members/sign-in');
        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_an_unapproved_account_is_refused(): void
    {
        $this->member->forceFill(['approved_at' => null])->save();
        $hash = $this->member->password;

        $this->actingAs($this->member)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])->assertForbidden();

        $this->assertSame($hash, $this->member->fresh()->password);
    }

    public function test_five_tries_in_ten_minutes_then_the_message(): void
    {
        $other = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->member)->post('/members/profile/other-sessions', ['password' => 'wrong-wrong-2026'])
                ->assertSessionHasErrors(['password' => 'The password is not right.'], null, 'otherSessions');
        }

        $hash = $this->member->fresh()->password;
        $this->actingAs($this->member)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])
            ->assertRedirect(route('members.profile'))
            ->assertSessionHasErrors(['password' => 'Too many tries. Please try again in 10 minutes.'], null, 'otherSessions');
        $this->assertSame($hash, $this->member->fresh()->password);

        // A new browser for the other member: the test session still holds the first member's password hash.
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->actingAs($other)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])
            ->assertSessionHas('status', 'Your other sessions are signed out.');

        $this->travel(11)->minutes();
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->actingAs($this->member)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])
            ->assertSessionHas('status', 'Your other sessions are signed out.');
    }

    public function test_it_keeps_two_factor_on(): void
    {
        $admin = User::factory()->withTwoFactor()->create(['password' => Hash::make(self::PASSWORD)]);
        $secret = $admin->two_factor_secret;

        $this->actingAs($admin)->post('/members/profile/other-sessions', ['password' => self::PASSWORD])->assertRedirect();

        $this->assertTrue($admin->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame($secret, $admin->fresh()->two_factor_secret);
    }
}
