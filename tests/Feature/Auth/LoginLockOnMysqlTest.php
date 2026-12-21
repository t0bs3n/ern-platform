<?php

namespace Tests\Feature\Auth;

use App\Auth\HashedLoginRateLimiter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\LoginRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The sign-in lock on the real collation of the server (R1-55). Only on MySQL and MariaDB: there the
 * database ignores capitals, accents, invisible characters and spaces at the end when it compares
 * addresses, and the lock must count exactly as the database compares, for a member and for an
 * unknown address alike. Otherwise the lock would tell a stranger who is a member.
 */
class LoginLockOnMysqlTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER = 'member@example.test';

    private const UNKNOWN = 'nobody@example.test';

    private const LOCKED = 'Too many attempts. Please wait';

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The collation of the e-mail column exists only on MySQL and MariaDB.');
        }
    }

    /**
     * Ways to type an address, and whether the database takes the result for the same address.
     * "%s" stands for the part before the @ with the change, built from "member" or "nobody".
     *
     * @return array<string, array{callable(string): string, bool}>
     */
    public static function spellings(): array
    {
        $inside = fn (string $extra) => fn (string $email) => substr($email, 0, 3).$extra.substr($email, 3);

        return [
            'capitals' => [fn (string $email) => strtoupper($email), true],
            'a zero-width space inside' => [$inside("\u{200B}"), true],
            'a zero-width joiner and a byte order mark inside' => [$inside("\u{200D}\u{FEFF}"), true],
            'a control character inside' => [$inside("\x01"), true],
            'an accent' => [fn (string $email) => str_replace('e', 'é', $email), true],
            'a combining accent' => [$inside("\u{0301}"), true],
            'a space at the end' => [fn (string $email) => $email.' ', true],
            'spaces and an invisible character at the end' => [fn (string $email) => $email."  \u{200B} ", true],
            'a no-break space at the end' => [fn (string $email) => $email."\u{00A0}", true],
            'an ordinary space inside' => [$inside(' '), false],
            'a no-break space inside' => [$inside("\u{00A0}"), false],
            'a tab inside' => [$inside("\t"), false],
            // Invisible on the screen, but not ignored by this collation.
            'a soft hyphen inside' => [$inside("\u{00AD}"), false],
            'a tab at the end' => [fn (string $email) => $email."\t", false],
            'a space in front' => [fn (string $email) => ' '.$email, false],
            'another letter' => [fn (string $email) => str_replace('b', 'p', $email), false],
            'a dot inside' => [$inside('.'), false],
        ];
    }

    private function key(string $email, string $ip = '203.0.113.7'): string
    {
        return app(LoginRateLimiter::class)->throttleKeyFor(
            Request::create('/members/sign-in', 'POST', ['email' => $email], server: ['REMOTE_ADDR' => $ip]),
        );
    }

    /** Whether the database finds the member with this typed address, by the query the sign-in uses. */
    private function findsMember(string $typed): bool
    {
        $request = Request::create('/members/sign-in', 'POST', ['email' => $typed]);

        return User::where('email', HashedLoginRateLimiter::address($request))->exists();
    }

    public function test_the_email_column_has_the_collation_the_lock_was_checked_with(): void
    {
        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'email');

        // With another collation, check again that equal sort weights mean equal addresses (see the hand-over note of R1-55).
        $this->assertSame('utf8mb4_unicode_ci', $column['collation']);
    }

    #[DataProvider('spellings')]
    public function test_a_spelling_shares_the_counter_exactly_when_the_database_finds_the_same_account(callable $spell, bool $same): void
    {
        User::factory()->create(['email' => self::MEMBER]);
        $typed = $spell(self::MEMBER);
        $this->assertNotSame(self::MEMBER, $typed);

        // What the database really does with this spelling.
        $this->assertSame($same, $this->findsMember($typed), 'The database compares this spelling differently than the test expects.');

        // The lock follows the database, for the member ...
        $this->assertSame($same, $this->key($typed) === $this->key(self::MEMBER));

        // ... and by the same rule for an address without an account.
        $this->assertSame($same, $this->key($spell(self::UNKNOWN)) === $this->key(self::UNKNOWN));

        // Never across accounts or networks.
        $this->assertNotSame($this->key($typed), $this->key($spell(self::UNKNOWN)));
        $this->assertNotSame($this->key($typed), $this->key($typed, '203.0.113.8'));
    }

    #[DataProvider('spellings')]
    public function test_through_the_form_the_lock_answers_alike_for_a_member_and_an_unknown_address(callable $spell, bool $same): void
    {
        User::factory()->create(['email' => self::MEMBER]);

        foreach ([self::MEMBER => '203.0.113.7', self::UNKNOWN => '203.0.113.8'] as $email => $ip) {
            $typed = $spell($email);
            $form = $this->withServerVariables(['REMOTE_ADDR' => $ip]);

            // Five wrong tries with the plain address, then one with the spelling.
            for ($i = 0; $i < 5; $i++) {
                $form->post('/members/sign-in', ['email' => $email, 'password' => 'wrong-password']);
            }
            $form->post('/members/sign-in', ['email' => $typed, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
            $locked = str_starts_with(session('errors')->first('email'), self::LOCKED);

            // The form cuts spaces at both ends before anything else, so those spellings arrive plain.
            $arrives = Str::trim($typed) === $email;
            $this->assertSame($same || $arrives, $locked, 'Wrong for '.($email === self::MEMBER ? 'the member' : 'the unknown address').'.');
            $this->assertGuest();
        }
    }

    public function test_invisible_characters_give_no_fresh_counter(): void
    {
        $user = User::factory()->create(['email' => self::MEMBER]);
        $form = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

        // Five wrong tries, each under another spelling that the database takes for the member.
        foreach (["mem\u{200B}ber@example.test", "member@exam\u{200D}ple.test", "m\x01ember@example.test", 'MEMBER@example.test', 'mémber@example.test'] as $typed) {
            $form->post('/members/sign-in', ['email' => $typed, 'password' => 'wrong-password'])
                ->assertSessionHasErrors(['email' => 'The e-mail address or the password is not right.']);
        }

        // The account is locked under every spelling, even with the right password.
        foreach ([self::MEMBER, "me\u{2060}mber@example.test", "member@example.test\u{0002}x"] as $n => $typed) {
            $form->post('/members/sign-in', ['email' => $typed, 'password' => 'password'])->assertSessionHasErrors('email');
            $this->assertSame($n < 2, str_starts_with(session('errors')->first('email'), self::LOCKED));
            $this->assertGuest();
        }

        // After the wait, a spelling with an invisible character signs the member in: it is the same account.
        $this->travel(61)->seconds();
        $form->post('/members/sign-in', ['email' => "mem\u{200B}ber@example.test", 'password' => 'password'])->assertRedirect('/members');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_successful_sign_in_under_another_spelling_clears_the_counter(): void
    {
        User::factory()->create(['email' => self::MEMBER]);
        $form = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

        for ($i = 0; $i < 4; $i++) {
            $form->post('/members/sign-in', ['email' => self::MEMBER, 'password' => 'wrong-password']);
        }
        $form->post('/members/sign-in', ['email' => "mem\u{200B}ber@example.test", 'password' => 'password'])->assertRedirect('/members');
        $this->post('/members/sign-out');

        for ($i = 0; $i < 4; $i++) {
            $form->post('/members/sign-in', ['email' => self::MEMBER, 'password' => 'wrong-password']);
        }
        $form->post('/members/sign-in', ['email' => self::MEMBER, 'password' => 'password'])->assertRedirect('/members');
    }

    public function test_equal_sort_weights_mean_equal_addresses_for_every_basic_character(): void
    {
        // Every character up to U+07FF, the general punctuation block (invisible characters, special
        // spaces) and a few others, in the middle and at the end of a short text: the groups the
        // database forms with "=" must be the groups the lock forms with its keys. The text is stored
        // in the form the sign-in looks up (lowercased by PHP first), because that is what the database compares.
        $collation = collect(Schema::getColumns('users'))->firstWhere('name', 'email')['collation'];
        DB::statement("create temporary table lock_probe (id int auto_increment primary key, s varchar(20) character set utf8mb4 collate {$collation}, k char(70) character set ascii null, key (s))");

        try {
            $rows = [];
            foreach ([...range(0, 0x7FF), ...range(0x2000, 0x206F), 0x3000, 0xFEFF, 0xFFFD, 0x1F600, 0xE0001] as $code) {
                $char = mb_chr($code, 'UTF-8');
                foreach (['a'.$char.'b', 'a '.$char] as $text) {
                    $lookedUp = HashedLoginRateLimiter::address(Request::create('/members/sign-in', 'POST', ['email' => $text]));
                    $rows[] = ['s' => $lookedUp, 'k' => $this->key($text)];
                }
            }
            foreach (array_chunk($rows, 2000) as $chunk) {
                DB::table('lock_probe')->insert($chunk);
            }

            $this->assertSame(0, DB::table(DB::raw('(select s from lock_probe group by s having count(distinct k) > 1) x'))->count(), 'One address for the database, two counters.');
            $this->assertSame(0, DB::table(DB::raw('(select k from lock_probe group by k having count(distinct s) > 1) x'))->count(), 'One counter, two addresses for the database.');
            $this->assertGreaterThan(1000, DB::table('lock_probe')->distinct()->count('k'));
        } finally {
            DB::statement('drop temporary table if exists lock_probe');
        }
    }

    public function test_the_database_is_asked_once_per_request(): void
    {
        // Only meaningful here: on SQLite the key needs no query at all.
        $request = Request::create('/members/sign-in', 'POST', ['email' => 'member@example.test'], server: ['REMOTE_ADDR' => '203.0.113.7']);
        $limiter = app(LoginRateLimiter::class);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $first = $limiter->throttleKeyFor($request);
        $this->assertGreaterThan(0, $queries, 'The first key asks the database for the sort weights.');

        $queries = 0;
        $this->assertSame($first, $limiter->throttleKeyFor($request));
        $this->assertSame(0, $queries, 'The second key of the same request comes from the request cache.');

        $request->merge(['email' => 'other@example.test']);
        $this->assertNotSame($first, $limiter->throttleKeyFor($request));
    }
}
