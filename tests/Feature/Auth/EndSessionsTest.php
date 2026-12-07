<?php

namespace Tests\Feature\Auth;

use App\Members\EndSessions;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** The helper that ends a member's sessions, and a reset (R1-30). */
class EndSessionsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array<string, mixed>> */
    private function rows(User $member, User $other): array
    {
        $row = fn (string $id, ?int $userId) => ['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->getTimestamp()];

        return [$row('m-1', $member->id), $row('m-2', $member->id), $row('o-1', $other->id), $row('guest', null)];
    }

    public function test_it_deletes_all_rows_of_the_member_and_no_others(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->create();
        $other = User::factory()->create();
        DB::table('sessions')->insert($this->rows($member, $other));

        $this->assertSame(2, app(EndSessions::class)->forUser($member));

        $this->assertEqualsCanonicalizing(['o-1', 'guest'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_it_keeps_the_given_session(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->create();
        $other = User::factory()->create();
        DB::table('sessions')->insert($this->rows($member, $other));

        $this->assertSame(1, app(EndSessions::class)->forUser($member, except: 'm-2'));

        $this->assertEqualsCanonicalizing(['m-2', 'o-1', 'guest'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_it_gives_a_new_remember_token(): void
    {
        $member = User::factory()->create(['remember_token' => 'old-token']);

        app(EndSessions::class)->forUser($member);

        $this->assertNotSame('old-token', $member->fresh()->remember_token);
        $this->assertSame(60, strlen($member->fresh()->remember_token));
    }

    public function test_it_does_nothing_harmful_with_another_session_driver(): void
    {
        $member = User::factory()->create();

        $this->assertSame('array', config('session.driver'));
        $this->assertSame(0, app(EndSessions::class)->forUser($member));
    }

    public function test_a_reset_deletes_every_session_row_of_the_member(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->create(['password' => Hash::make('the-old-password-2026')]);
        $other = User::factory()->create();
        DB::table('sessions')->insert($this->rows($member, $other));
        $token = Password::broker()->createToken($member);

        $this->post('/members/reset-password', [
            'token' => $token, 'email' => $member->email,
            'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('A-new-password-2026', $member->fresh()->password));
        $this->assertEqualsCanonicalizing(['o-1', 'guest'], DB::table('sessions')->where('id', '!=', session()->getId())->pluck('id')->all());
    }

    public function test_a_second_session_becomes_a_guest_after_a_reset(): void
    {
        $member = User::factory()->create(['password' => Hash::make('the-old-password-2026')]);
        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-old-password-2026'])->assertRedirect();
        $this->get('/members')->assertOk();
        $deviceB = session()->all();

        // The reset runs on another device, as a guest.
        $this->app['auth']->forgetGuards();
        session()->flush();
        $token = Password::broker()->createToken($member);
        $this->post('/members/reset-password', [
            'token' => $token, 'email' => $member->email,
            'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026',
        ])->assertRedirect(route('login'));

        $this->app['auth']->forgetGuards();
        session()->flush();
        session()->put($deviceB);
        $this->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_web_group_checks_the_password_hash_of_the_session(): void
    {
        $web = app(Kernel::class)->getMiddlewareGroups()['web'];

        $this->assertSame(1, count(array_filter($web, fn ($m) => $m === AuthenticateSession::class)));
    }
}
