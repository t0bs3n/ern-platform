<?php

namespace Tests\Feature;

use App\Auth\HashedLoginRateLimiter;
use App\Members\ActivationLink;
use App\Members\EndSessions;
use App\Models\Conference;
use App\Models\LectureProposal;
use App\Models\Publication;
use App\Models\Submission;
use App\Models\User;
use App\Support\LimitKey;
use App\Teaching\ProposalLink;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\LoginRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R1-37: no internet address or browser detail in the session table, and no readable address or
 * e-mail address in the cache table. These tests use the real database cache, as the server does.
 */
class NoAddressesStoredTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'nora.test@example.test';

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['IPv4' => ['203.0.113.7'], 'IPv6' => ['2001:db8:1:2::7']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /**
     * The limiters are resolved while the application boots, so the database cache must be chosen
     * before that (as on the server), not by a config change inside the test.
     */
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->afterBootstrapping(LoadConfiguration::class, fn ($app) => $app['config']->set('cache.default', 'database'));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * Every cache key must be free of readable addresses and of the exact old forms (the framework stores a
     * named limit under md5(limiter name + key) and an unnamed one under prefix + sha1(host|address)), and
     * every key in $expected (without the cache prefix) must really be stored: so the test fails if a limiter
     * goes back to plain values.
     *
     * @param  list<string>  $expected  the keys the form must have left, as the framework stores them
     * @param  list<string>  $oldKeys  the keys the form used to leave
     */
    private function assertNoReadableKeys(string $ip, array $expected, array $oldKeys = []): void
    {
        $prefix = (string) config('cache.prefix');
        $keys = DB::table('cache')->pluck('key')->all();
        $this->assertNotEmpty($keys, 'The form left no limit counter, so this check could not fail.');

        foreach ($expected as $key) {
            $this->assertContains($prefix.$key, $keys, 'The limit key is not the keyed form: '.$key);
        }

        $email = strtolower(self::EMAIL);
        $plain = [$ip, self::EMAIL, $email, bin2hex(substr((string) inet_pton($ip), 0, 8))];
        $old = [
            md5('join'.'join-ip|'.$ip), md5('join'.'join-mail|'.sha1($email)),
            md5('password-reset'.'reset-ip|'.$ip), md5('password-reset'.'reset-mail|'.sha1($email)),
            md5('activation'.'activation|'.$ip),
            md5('run-schedule'.$ip), 'run-schedule'.sha1('localhost|'.$ip), 'run-schedule'.sha1('|'.$ip),
            'activation-link-ip:'.$ip, 'sign-in-wrong|'.$ip,
            ...$oldKeys,
        ];
        foreach ($keys as $key) {
            $this->assertStringNotContainsString('@', $key);
            $this->assertDoesNotMatchRegularExpression('/\b\d{1,3}(\.\d{1,3}){3}\b/', $key);
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{1,4}(:[0-9a-f]{0,4}){2,}/i', $key);
            foreach ($plain as $value) {
                $this->assertStringNotContainsString($value, $key);
                $this->assertStringNotContainsString(md5($value), $key);
                $this->assertStringNotContainsString(sha1($value), $key);
            }
            foreach ($old as $form) {
                $this->assertStringNotContainsString($form, $key);
            }
        }
    }

    private function network(string $ip): string
    {
        return LimitKey::network(Request::create('/', 'GET', server: ['REMOTE_ADDR' => $ip]));
    }

    /** The key of the sign-in lock for a typed address (R1-55: built from how the database compares addresses). */
    private function loginKey(string $email, string $ip): string
    {
        $key = app(LoginRateLimiter::class)->throttleKeyFor(Request::create('/members/sign-in', 'POST', ['email' => $email], server: ['REMOTE_ADDR' => $ip]));
        $this->assertMatchesRegularExpression('/\Alogin\|[0-9a-f]{64}\z/', $key);

        return $key;
    }

    private function fromAddress(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_failed_sign_in(string $ip): void
    {
        User::factory()->create(['email' => self::EMAIL]);

        $this->fromAddress($ip)->post('/members/sign-in', ['email' => self::EMAIL, 'password' => 'wrong-password']);
        $this->post('/members/sign-in', ['email' => 'nobody@example.test', 'password' => 'wrong-password']);

        $this->assertNoReadableKeys($ip, [
            $this->loginKey(self::EMAIL, $ip),
            $this->loginKey('nobody@example.test', $ip),
            LimitKey::for('sign-in-wrong', $this->network($ip)),
        ], [self::EMAIL.'|'.$ip, 'nobody@example.test|'.$ip]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_concern_report(string $ip): void
    {
        config(['ern.concern.address' => 'ombudsperson@example.test']);

        $this->fromAddress($ip)->post('/report-a-concern', [
            'concern_events' => ['ERN Discord'], 'concern_type' => 'Safety and security',
            'concern_description' => 'cachemarker description', 'concern_email' => self::EMAIL,
        ])->assertRedirect('/report-a-concern');

        $this->assertNoReadableKeys($ip, [
            md5('concern'.LimitKey::for('concern-net', $this->network($ip))),
            md5('concern'.LimitKey::for('concern-net-day', $this->network($ip))),
        ]);
        foreach (DB::table('cache')->get() as $row) {
            $this->assertStringNotContainsString('cachemarker', json_encode($row));
        }
        $this->assertSame(0, DB::table('jobs')->count());
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_join(string $ip): void
    {
        $this->fromAddress($ip)->post('/join', [
            'first_name' => 'Nora', 'last_name' => 'Test', 'email' => self::EMAIL, 'institution' => 'Example University (example)',
            'country' => 'Norway', 'city' => 'Kristiansand', 'career_stage' => 'PhD student', 'interests' => 'Esports psychology',
            'discord_name' => 'nora.test', 'agree' => '1',
        ]);

        $this->assertNoReadableKeys($ip, [
            md5('join'.LimitKey::for('join-ip', $this->network($ip))),
            md5('join'.LimitKey::for('join-mail', strtolower(self::EMAIL))),
            LimitKey::for('form-mail-sent', now('UTC')->format('Y-m-d')),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_the_proposal_form_leaves_no_plain_address_in_the_cache(string $ip): void
    {
        $this->fromAddress($ip)->post('/teaching/propose', [
            'title' => 'An invented lecture', 'description' => 'An invented description.', 'level' => 'Master', 'format' => 'Other',
            'name' => 'Nora Test', 'email' => self::EMAIL,
        ])->assertSessionHasNoErrors();

        $this->assertNoReadableKeys($ip, [
            md5('lecture-proposal'.LimitKey::for('proposal-flood', $this->network($ip))),
            LimitKey::for('proposal-net', $this->network($ip)),
            LimitKey::for('proposal-mail', strtolower(self::EMAIL)),
            'proposal-site',
        ]);
    }

    #[DataProvider('addresses')]
    public function test_the_submit_tab_leaves_no_plain_address_in_the_cache(string $ip): void
    {
        $this->travelTo('2027-03-01 12:00:00');
        Conference::factory()->upcoming()->create([
            'slug' => 'exnext', 'name' => 'EXNEXT', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'submissions_on_platform' => true,
            'submission_deadline_at' => '2027-03-10 04:59:00', 'submission_strands' => ['Technology'], 'submission_word_limit' => 500,
        ]);
        $sections = ['sub_s0' => 'One', 'sub_s1' => 'Two', 'sub_s2' => 'Three', 'sub_s3' => 'Four', 'sub_s4' => 'Five', 'sub_s5' => 'Six'];

        $this->fromAddress($ip)->post('/conferences/exnext/submit', [
            'do' => 'submit', 'sub_title' => 'An invented title', 'sub_format' => 'talk', 'sub_strand' => 'Technology', 'sub_name' => 'Nora Test', 'sub_email' => self::EMAIL,
            'sub_affiliation' => 'Example University (example)', 'sub_keywords' => 'a, b, c', 'sub_registration' => '1', 'sub_agreed' => '1',
        ] + $sections)->assertOk()->assertSee('Thank you, your abstract is submitted');

        $this->assertNoReadableKeys($ip, [
            md5('conference-submit'.LimitKey::for('submit-flood', $this->network($ip))),
            LimitKey::for('submission-net', $this->network($ip)),
            LimitKey::for('submission-mail', strtolower(self::EMAIL)),
            'submission-site',
        ]);
    }

    #[DataProvider('addresses')]
    public function test_the_private_link_limit_leaves_no_plain_address_or_token_in_the_cache(string $ip): void
    {
        $proposal = LectureProposal::factory()->create();
        $token = ProposalLink::issue($proposal);

        $this->fromAddress($ip)->get('/teaching/my-lectures/'.$token)->assertOk();

        $this->assertNoReadableKeys($ip, [
            md5('my-lectures-link'.LimitKey::for('my-lectures-net', $this->network($ip))),
        ], [$token]);
    }

    #[DataProvider('addresses')]
    public function test_send_me_my_link_again_leaves_no_plain_address_or_token_in_the_cache(string $ip): void
    {
        LectureProposal::factory()->create(['email' => self::EMAIL]);

        $this->fromAddress($ip)->post('/teaching/my-lectures/link', ['email' => self::EMAIL])->assertSessionHasNoErrors();

        $this->assertNoReadableKeys($ip, [
            md5('my-lectures-resend'.LimitKey::for('my-lectures-resend-net', $this->network($ip))),
            md5('my-lectures-resend'.LimitKey::for('my-lectures-resend-mail', strtolower(self::EMAIL))),
            LimitKey::for('my-lectures-resend-site'),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_send_me_my_link_again_for_submissions_leaves_no_plain_address_or_token_in_the_cache(string $ip): void
    {
        Submission::factory()->create(['email' => self::EMAIL]);

        $this->fromAddress($ip)->post('/submissions/link', ['email' => self::EMAIL])->assertSessionHasNoErrors();

        $this->assertNoReadableKeys($ip, [
            md5('submission-resend'.LimitKey::for('submission-resend-net', $this->network($ip))),
            md5('submission-resend'.LimitKey::for('submission-resend-mail', strtolower(self::EMAIL))),
            LimitKey::for('submission-resend-site'),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_the_member_limit_of_my_lectures_leaves_no_plain_address_in_the_cache(string $ip): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 4]);

        $this->actingAs($member)->fromAddress($ip)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/withdraw')->assertRedirect();

        $this->assertNoReadableKeys($ip, [
            md5('my-lectures-member'.LimitKey::for('my-lectures-member', (string) $member->id)),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_forgot_password(string $ip): void
    {
        User::factory()->create(['email' => self::EMAIL]);

        $this->fromAddress($ip)->post('/members/forgot-password', ['email' => self::EMAIL]);

        $this->assertNoReadableKeys($ip, [
            md5('password-reset'.LimitKey::for('reset-ip', $this->network($ip))),
            md5('password-reset'.LimitKey::for('reset-mail', ...app(HashedLoginRateLimiter::class)->identity(self::EMAIL))),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_an_activation_link(string $ip): void
    {
        $member = User::factory()->withoutPassword()->unverified()->create(['email' => self::EMAIL]);

        $this->fromAddress($ip)->get(ActivationLink::for($member))->assertOk();

        $this->assertNoReadableKeys($ip, [md5('activation'.LimitKey::for('activation', $this->network($ip)))]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_asking_for_a_new_activation_link(string $ip): void
    {
        $member = User::factory()->withoutPassword()->unverified()->create(['email' => self::EMAIL]);
        parse_str((string) parse_url(ActivationLink::for($member), PHP_URL_QUERY), $query);

        $this->fromAddress($ip)->post(route('members.activate.resend', $member), ['expires' => $query['expires'], 'hash' => $query['hash'], 'signature' => $query['signature']])->assertOk();

        $this->assertNoReadableKeys($ip, [
            md5('activation'.LimitKey::for('activation', $this->network($ip))),
            LimitKey::for('activation-link-ip', $this->network($ip)),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_member_message(string $ip): void
    {
        $me = User::factory()->create(['slug' => 'nora-sender', 'listed_in_directory' => true]);
        User::factory()->create(['slug' => 'rafael-monteiro', 'email' => 'rafael@example.test', 'listed_in_directory' => true, 'open_to_collaboration' => true]);

        $this->fromAddress($ip)->actingAs($me)->post('/members/rafael-monteiro/contact', ['contact_message' => 'Hello from an invented member.']);

        $keys = implode(' ', DB::table('cache')->pluck('key')->all());
        $this->assertStringNotContainsString('rafael-monteiro', $keys);
        $this->assertNoReadableKeys($ip, [
            md5('member-contact'.LimitKey::for('contact-pair', (string) $me->id, 'rafael-monteiro')),
        ], [md5('member-contact'.'contact-pair|'.$me->id.'|rafael-monteiro')]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_search_and_the_feeds(string $ip): void
    {
        foreach (['/database?q=esports', '/feed/news.xml', '/feed/database.xml', '/events.ics'] as $url) {
            $this->fromAddress($ip)->get($url)->assertOk();
        }

        $this->assertNoReadableKeys($ip, [
            md5('database-search'.LimitKey::for('database-search-net', $this->network($ip))),
            md5('public-feeds'.LimitKey::for('public-feeds-net', $this->network($ip))),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_problem_report(string $ip): void
    {
        Publication::factory()->create(['slug' => 'scholz-2022']);

        $this->fromAddress($ip)->post('/database/scholz-2022/report', ['note' => 'The year is wrong.']);

        $this->assertNoReadableKeys($ip, [md5('publication-report'.LimitKey::for('report-ip', $this->network($ip)))]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_a_wrong_two_factor_code_as_guest(string $ip): void
    {
        $this->fromAddress($ip)->post('/members/two-factor-challenge', ['code' => '000000']);

        $this->assertNoReadableKeys($ip, [
            md5('two-factor'.'minute|'.LimitKey::for('net', $this->network($ip))),
            md5('two-factor'.'day|'.LimitKey::for('net', $this->network($ip))),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_nothing_readable_in_the_cache_after_the_scheduler_address(string $ip): void
    {
        config(['ern.schedule_token' => str_repeat('t', 64)]);
        Artisan::shouldReceive('call')->once()->with('schedule:run')->andReturn(0);

        $this->fromAddress($ip)->get('/system/run-schedule/'.str_repeat('t', 64))->assertNoContent();

        $this->assertNoReadableKeys($ip, [md5('run-schedule'.LimitKey::for('run-schedule', $this->network($ip)))]);
    }

    public function test_the_framework_lock_is_the_keyed_one(): void
    {
        $this->assertInstanceOf(HashedLoginRateLimiter::class, app(LoginRateLimiter::class));
    }

    public function test_the_sign_in_lock_still_counts_per_address_and_network(): void
    {
        User::factory()->create(['email' => 'member@example.test']);
        $wrong = ['email' => 'member@example.test', 'password' => 'wrong-password'];
        $right = ['email' => 'member@example.test', 'password' => 'password'];

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/members/sign-in', $wrong);
        }

        // The locked address is refused, even with the right password.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/members/sign-in', $right)->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many attempts. Please wait', session('errors')->first('email'));
        $this->assertGuest();

        // Another address is not.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->post('/members/sign-in', $right)->assertRedirect('/members');
        $this->assertAuthenticated();
        auth()->logout();

        // A minute later the first address works again.
        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/members/sign-in', $right)->assertRedirect('/members');
    }

    public function test_after_a_sign_in_the_session_row_has_no_address_and_no_browser_details(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->create(['password' => Hash::make('the-password-2026')]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->withHeader('User-Agent', 'TestBrowser/1.0 (invented)')
            ->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-password-2026'])->assertRedirect('/members');
        $this->get('/members')->assertOk();

        $rows = DB::table('sessions')->where('user_id', $member->id)->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->ip_address);
        $this->assertNull($rows[0]->user_agent);
    }

    public function test_a_guest_page_view_leaves_no_address_in_the_session_table(): void
    {
        config(['session.driver' => 'database']);

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::7'])->withHeader('User-Agent', 'TestBrowser/1.0 (invented)')
            ->get('/members/sign-in')->assertOk();

        $this->assertGreaterThan(0, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('sessions')->whereNotNull('ip_address')->orWhereNotNull('user_agent')->count());
    }

    public function test_ending_sessions_still_finds_the_members_rows(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->create(['password' => Hash::make('the-password-2026')]);
        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-password-2026'])->assertRedirect('/members');
        $this->assertSame(1, DB::table('sessions')->where('user_id', $member->id)->count());

        $this->assertSame(1, app(EndSessions::class)->forUser($member));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
    }

    public function test_the_migration_empties_old_addresses(): void
    {
        DB::table('sessions')->insert([
            ['id' => 'old-1', 'user_id' => null, 'ip_address' => '203.0.113.7', 'user_agent' => 'TestBrowser', 'payload' => '', 'last_activity' => now()->getTimestamp()],
            ['id' => 'old-2', 'user_id' => null, 'ip_address' => '2001:db8::1', 'user_agent' => null, 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ]);

        (require database_path('migrations/2026_12_10_100000_empty_addresses_in_sessions_table.php'))->up();

        $this->assertSame(2, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('sessions')->whereNotNull('ip_address')->orWhereNotNull('user_agent')->count());
    }
}
