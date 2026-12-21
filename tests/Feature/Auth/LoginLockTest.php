<?php

namespace Tests\Feature\Auth;

use App\Auth\HashedLoginRateLimiter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\LoginRateLimiter;
use Tests\TestCase;

/**
 * The sign-in lock counts by account, not by the spelling of the typed address (R1-55).
 * These tests run on every database. What only MySQL and MariaDB do (invisible characters, accents)
 * is in LoginLockOnMysqlTest.
 */
class LoginLockTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'member@example.test';

    private const LOCKED = 'Too many attempts. Please wait';

    private function wrong(string $email, string $ip, int $times = 5): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/members/sign-in', ['email' => $email, 'password' => 'wrong-password']);
        }
    }

    private function assertLocked(string $email, string $ip, string $password = 'password'): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/members/sign-in', ['email' => $email, 'password' => $password])
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith(self::LOCKED, session('errors')->first('email'));
        $this->assertGuest();
    }

    private function key(mixed $email, string $ip = '203.0.113.7'): string
    {
        return app(LoginRateLimiter::class)->throttleKeyFor(
            Request::create('/members/sign-in', 'POST', ['email' => $email], server: ['REMOTE_ADDR' => $ip]),
        );
    }

    public function test_capitals_share_one_counter(): void
    {
        User::factory()->create(['email' => self::EMAIL]);

        $this->wrong('MEMBER@example.test', '203.0.113.7', 2);
        $this->wrong('Member@Example.Test', '203.0.113.7', 2);
        $this->wrong(self::EMAIL, '203.0.113.7', 1);

        $this->assertLocked(self::EMAIL, '203.0.113.7');
        $this->assertLocked('mEmBeR@example.test', '203.0.113.7');
    }

    public function test_another_account_on_the_same_network_is_not_locked(): void
    {
        User::factory()->create(['email' => self::EMAIL]);
        $other = User::factory()->create(['email' => 'other@example.test']);

        $this->wrong(self::EMAIL, '203.0.113.7');
        $this->assertLocked(self::EMAIL, '203.0.113.7');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => 'other@example.test', 'password' => 'password'])
            ->assertRedirect('/members');
        $this->assertAuthenticatedAs($other);
    }

    public function test_the_same_account_from_another_address_is_not_locked(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);

        $this->wrong(self::EMAIL, '203.0.113.7');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->post('/members/sign-in', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_successful_sign_in_clears_the_counter_under_every_spelling(): void
    {
        User::factory()->create(['email' => self::EMAIL]);

        $this->wrong(self::EMAIL, '203.0.113.7', 4);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => 'MEMBER@Example.test', 'password' => 'password'])
            ->assertRedirect('/members');
        $this->post('/members/sign-out');
        $this->assertGuest();

        // Four more wrong tries fit again: the counter started at zero.
        $this->wrong(self::EMAIL, '203.0.113.7', 4);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertRedirect('/members');
    }

    public function test_an_unknown_address_locks_on_its_own_counter_like_a_member(): void
    {
        User::factory()->create(['email' => self::EMAIL]);

        $this->wrong('Nobody@Example.test', '203.0.113.7');

        // The same answer as for a locked member, also under other capitals.
        $this->assertLocked('nobody@example.test', '203.0.113.7', 'wrong-password');
        $this->assertLocked('NOBODY@example.test', '203.0.113.7', 'wrong-password');

        // Another unknown address and the member are not locked by it.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => 'nobody-else@example.test', 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'The e-mail address or the password is not right.']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertRedirect('/members');
    }

    public function test_the_key_holds_nothing_readable(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);

        foreach ([self::EMAIL, 'nobody@example.test'] as $email) {
            $key = $this->key($email);

            $this->assertMatchesRegularExpression('/\Alogin\|[0-9a-f]{64}\z/', $key);
            foreach ([$email, bin2hex($email), md5($email), sha1($email), hash('sha256', $email), '203.0.113.7', 'user:'.$user->id, 'account:'.$user->id] as $plain) {
                $this->assertStringNotContainsString($plain, $key);
            }
        }
    }

    public function test_the_key_is_the_same_for_a_member_and_a_stranger_typing_alike(): void
    {
        // Nothing is looked up for the key: it does not change when the account appears.
        $before = [$this->key(self::EMAIL), $this->key('MEMBER@example.test'), $this->key('nobody@example.test')];
        User::factory()->create(['email' => self::EMAIL]);

        $this->assertSame($before, [$this->key(self::EMAIL), $this->key('MEMBER@example.test'), $this->key('nobody@example.test')]);
        $this->assertSame($before[0], $before[1]);
        $this->assertNotSame($before[0], $before[2]);
        $this->assertNotSame($before[0], $this->key(self::EMAIL, '203.0.113.8'));
    }

    public function test_a_typed_text_that_looks_like_an_internal_key_reaches_no_account(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);
        $memberKey = $this->key(self::EMAIL);
        $hex = bin2hex(self::EMAIL);

        $lookalikes = [
            'user:'.$user->id, 'account:'.$user->id, 'account:'.$user->id.'|203.0.113.7', (string) $user->id,
            'bytes', 'weights', $hex, "bytes\n".$hex, "weights\n".$hex, "bytes\n".$hex."\n203.0.113.7",
            self::EMAIL."\n203.0.113.7", $memberKey, substr($memberKey, 6),
        ];
        foreach ($lookalikes as $typed) {
            $this->assertNotSame($memberKey, $this->key($typed), 'This typed text shares the counter of the member.');
        }

        // And through the form: five wrong tries with such a text do not lock the member.
        $this->wrong('account:'.$user->id, '203.0.113.7');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/members/sign-in', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_list_broken_text_or_an_overlong_text_is_the_empty_address(): void
    {
        $empty = $this->key('');

        $this->assertSame($empty, $this->key(['x', 'y']));
        $this->assertSame($empty, $this->key("member\xff@example.test"));
        $this->assertSame($empty, $this->key(str_repeat('a', 256)));
        $this->assertNotSame($empty, $this->key(str_repeat('a', 255)));

        $request = Request::create('/members/sign-in', 'POST', ['email' => "MEMBER\xff@example.test"]);
        $this->assertSame('', HashedLoginRateLimiter::address($request));
        $request = Request::create('/members/sign-in', 'POST', ['email' => 'MEMBER@Example.test']);
        $this->assertSame(self::EMAIL, HashedLoginRateLimiter::address($request));
    }

    public function test_a_database_error_does_not_break_the_lock_and_logs_only_the_kind_of_error(): void
    {
        // A MySQL connection that cannot be reached: the question about the sort weights fails.
        config(['database.connections.unreachable' => array_merge((array) config('database.connections.mysql'), [
            'driver' => 'mysql', 'url' => null, 'host' => '127.0.0.1', 'port' => 1, 'unix_socket' => '',
            'options' => [\PDO::ATTR_TIMEOUT => 2],
        ])]);
        $default = config('database.default');
        Log::spy();

        try {
            config(['database.default' => 'unreachable']);
            $key = $this->key(self::EMAIL);
            $capitals = $this->key('MEMBER@example.test');
            $other = $this->key('other@example.test');
        } finally {
            config(['database.default' => $default]);
        }

        $this->assertMatchesRegularExpression('/\Alogin\|[0-9a-f]{64}\z/', $key);
        $this->assertSame($key, $capitals);
        $this->assertNotSame($key, $other);

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context): bool {
                $text = $message.json_encode($context);

                return array_keys($context) === ['error'] && class_exists($context['error'])
                    && ! str_contains($text, 'member') && ! str_contains($text, 'example.test') && ! str_contains($text, '203.0.113');
            })
            ->times(3);
    }
}
