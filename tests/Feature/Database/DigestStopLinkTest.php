<?php

namespace Tests\Feature\Database;

use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use App\Members\AnonymizeMember;
use App\Models\User;
use App\Search\PublicationQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R6-07: the one-click stop link of the saved-search e-mail. Invented members only; nothing is sent. */
class DigestStopLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'UTC'));
        $this->member = User::factory()->create(['first_name' => 'Maja', 'last_name' => 'Zeller', 'email' => 'maja.zeller@example.test', 'created_at' => '2026-11-01 08:00:00']);
        $this->other = User::factory()->create(['first_name' => 'Jonas', 'last_name' => 'Weber', 'email' => 'jonas.weber@example.test']);
    }

    private function address(string $token): string
    {
        return '/saved/stop-emails/'.$token;
    }

    private function search(User $user, string $word, string $frequency = 'week', ?string $checked = '2027-01-20 00:00:00'): int
    {
        $params = PublicationQuery::fromArray(['q' => $word])->toParams();

        return DB::table('saved_searches')->insertGetId([
            'user_id' => $user->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => $frequency, 'digest_checked_at' => $frequency === 'none' ? null : $checked,
            'created_at' => '2027-01-15 08:00:00', 'updated_at' => '2027-01-15 08:00:00',
        ]);
    }

    /** @return array<int, array{string, ?string}> id => [frequency, checked] */
    private function state(User $user): array
    {
        return DB::table('saved_searches')->where('user_id', $user->id)->orderBy('id')->get()
            ->mapWithKeys(fn ($r) => [$r->id => [$r->email_frequency, $r->digest_checked_at]])->all();
    }

    private function recordFile(): string
    {
        return config('ern.withdrawal_folder').'/searches-2027-02.txt';
    }

    private function assertThreeHeaders($response): void
    {
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    // The class

    public function test_issue_stores_only_the_sha256_and_returns_a_48_character_token(): void
    {
        $token = DigestStopLink::issue($this->member);

        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{48}\z/', $token);
        $row = DB::table('digest_stop_links')->first();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertSame($this->member->id, (int) $row->user_id);
        $this->assertSame('2027-02-01 10:00:00', $row->created_at);
        $this->assertStringNotContainsString($token, json_encode((array) $row));
        $this->assertNotSame($token, DigestStopLink::issue($this->member));
        $this->assertSame(config('app.url').'/saved/stop-emails/'.$token, DigestStopLink::url($token));
        $this->assertSame($this->member->id, DigestStopLink::find($token)?->id);
    }

    public function test_find_refuses_a_wrong_shape_without_a_query(): void
    {
        $token = DigestStopLink::issue($this->member);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        foreach ([substr($token, 0, 47), $token.'a', substr($token, 0, 47).'.', $token."\n", '', str_repeat('é', 48)] as $wrong) {
            $this->assertNull(DigestStopLink::find($wrong));
        }
        $this->assertSame([], $queries);

        $this->assertNotNull(DigestStopLink::find($token));
        $this->assertNotSame([], $queries);
    }

    // The pages

    public function test_get_shows_the_button_page_and_changes_nothing(): void
    {
        $token = DigestStopLink::issue($this->member);
        $id = $this->search($this->member, 'stress');
        $before = $this->state($this->member);

        $html = $this->get($this->address($token))->assertOk()
            ->assertSee('Stop the e-mails for your saved searches?')
            ->assertSee('If you press the button, you get no more e-mails about new entries for any of your saved searches. Your searches stay in your library.')
            ->assertSee('Stop these e-mails')
            ->assertSee('<title>Stop e-mails', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<form method="POST">\s*<button type="submit" class="btn btn-primary">Stop these e-mails<\/button>\s*<\/form>/', $html);
        $this->assertStringNotContainsString('_token', $html);
        $this->assertSame($before, $this->state($this->member));
        $this->assertSame('week', $this->state($this->member)[$id][0]);
        $this->assertFileDoesNotExist($this->recordFile());
    }

    public function test_get_never_prints_the_token(): void
    {
        $token = DigestStopLink::issue($this->member);

        $this->assertStringNotContainsString($token, $this->get($this->address($token))->assertOk()->getContent());
        $this->assertStringNotContainsString($token, $this->post($this->address($token))->assertOk()->getContent());
        $this->assertStringNotContainsString($token, $this->get($this->address(str_repeat('z', 48)))->assertNotFound()->getContent());
    }

    public function test_a_post_with_the_mail_programs_body_and_no_cookie_stops_every_search_of_that_member_only(): void
    {
        // As on a server: the forgery check is on, the post has no token, no cookie and no browser header.
        $this->app->instance('env', 'staging');
        $token = DigestStopLink::issue($this->member);
        $a = $this->search($this->member, 'stress');
        $b = $this->search($this->member, 'burnout', 'month', '2027-01-10 00:00:00');
        $c = $this->search($this->member, 'already off', 'none');
        $theirs = $this->search($this->other, 'stress');
        $otherBefore = $this->state($this->other);

        $response = $this->call('POST', $this->address($token), [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'List-Unsubscribe=One-Click');

        $response->assertOk()->assertSee('You get no more e-mails for your saved searches.');
        $this->assertSame([$a => ['none', null], $b => ['none', null], $c => ['none', null]], $this->state($this->member));
        $this->assertSame($otherBefore, $this->state($this->other));
        $this->assertSame('week', $this->state($this->other)[$theirs][0]);
    }

    public function test_a_post_with_a_multipart_body_and_with_no_body_stops_too(): void
    {
        $this->app->instance('env', 'staging');
        $one = DigestStopLink::issue($this->member);
        $two = DigestStopLink::issue($this->other);
        $a = $this->search($this->member, 'stress');
        $b = $this->search($this->other, 'stress');

        $this->call('POST', $this->address($one), ['List-Unsubscribe' => 'One-Click'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'])->assertOk();
        $this->call('POST', $this->address($two))->assertOk();

        $this->assertSame('none', $this->state($this->member)[$a][0]);
        $this->assertSame('none', $this->state($this->other)[$b][0]);
    }

    public function test_a_cross_site_post_is_accepted_on_this_address(): void
    {
        $this->app->instance('env', 'staging');
        $token = DigestStopLink::issue($this->member);
        $a = $this->search($this->member, 'stress');

        $this->call('POST', $this->address($token), [], [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->assertOk();

        $this->assertSame('none', $this->state($this->member)[$a][0]);
    }

    public function test_the_searches_stay_and_digest_checked_at_is_empty(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');
        $this->search($this->member, 'burnout', 'month');

        $this->post($this->address($token))->assertOk();

        $this->assertSame(2, DB::table('saved_searches')->where('user_id', $this->member->id)->count());
        $this->assertSame(0, DB::table('saved_searches')->where('user_id', $this->member->id)->whereNotNull('digest_checked_at')->count());
        $this->assertSame(1, DB::table('digest_stop_links')->count(), 'The link row stays.');
    }

    public function test_a_second_post_gives_the_same_page_byte_for_byte_and_writes_no_second_line(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');

        $first = $this->post($this->address($token))->assertOk()->getContent();
        $second = $this->post($this->address($token))->assertOk()->getContent();

        $this->assertSame($first, $second);
        $this->assertCount(1, file($this->recordFile()));
        // A GET afterwards shows the button page again.
        $this->get($this->address($token))->assertOk()->assertSee('Stop these e-mails');
    }

    public function test_a_member_with_nothing_on_gets_the_same_page(): void
    {
        $token = DigestStopLink::issue($this->member);
        $on = DigestStopLink::issue($this->other);
        $this->search($this->other, 'stress');

        $this->assertSame($this->post($this->address($on))->getContent(), $this->post($this->address($token))->assertOk()->getContent());
        $this->assertCount(1, file($this->recordFile()), 'Only the member who had e-mails on is written.');
    }

    public function test_the_record_line_is_written_after_the_commit(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');
        $this->search($this->member, 'burnout', 'month');
        $inside = null;
        // The line is not there while the transaction still runs.
        DB::listen(function ($query) use (&$inside) {
            if (str_starts_with($query->sql, 'update "saved_searches"') || str_starts_with($query->sql, 'update `saved_searches`')) {
                $inside = file_exists($this->recordFile());
            }
        });

        $this->post($this->address($token))->assertOk();

        $this->assertFalse($inside);
        $created = CarbonImmutable::parse('2026-11-01 08:00:00', 'UTC')->getTimestamp();
        $this->assertSame(CarbonImmutable::now('UTC')->getTimestamp().' member '.$this->member->id.' '.$created." emails-off\n", file_get_contents($this->recordFile()));
        $this->assertStringNotContainsString('stress', file_get_contents($this->recordFile()));
    }

    public function test_no_line_when_nothing_was_on_or_the_creation_time_is_empty(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress', 'none');
        $this->post($this->address($token))->assertOk();
        $this->assertFileDoesNotExist($this->recordFile());

        $this->search($this->member, 'burnout');
        DB::table('users')->where('id', $this->member->id)->update(['created_at' => null]);
        $this->post($this->address($token))->assertOk();
        $this->assertFileDoesNotExist($this->recordFile());
        $this->assertSame(['none'], array_values(array_unique(array_column($this->state($this->member), 0))));
    }

    public function test_a_failing_record_write_still_stops(): void
    {
        Log::spy();
        config(['ern.withdrawal_folder' => '/proc/ern-no-such-folder/x']);
        $token = DigestStopLink::issue($this->member);
        $id = $this->search($this->member, 'stress');

        $this->post($this->address($token))->assertOk()->assertSee('You get no more e-mails');

        $this->assertSame('none', $this->state($this->member)[$id][0]);
        Log::shouldHaveReceived('warning')->once()->with('A stopped saved-search e-mail could not be recorded.', \Mockery::on(fn ($c) => array_keys($c) === ['error']));
    }

    // Links that do not work

    public function test_unknown_expired_and_ended_tokens_give_the_same_404_for_get_and_post(): void
    {
        $this->search($this->member, 'stress');
        $old = DigestStopLink::issue($this->member);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $old))->update(['created_at' => '2026-08-05 10:00:00']); // 180 days and 0 s before
        $justOld = DigestStopLink::issue($this->member);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $justOld))->update(['created_at' => '2026-08-05 10:00:00']);
        $edge = DigestStopLink::issue($this->member);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $edge))->update(['created_at' => '2026-08-05 10:00:01']); // 180 days minus 1 s
        $ended = User::factory()->create(['membership_ended_at' => '2027-01-01 00:00:00']);
        $endedToken = DigestStopLink::issue($ended);
        $this->search($ended, 'stress');

        $pages = [];
        foreach (['unknown' => str_repeat('a', 48), 'expired' => $old, 'ended' => $endedToken] as $name => $token) {
            $get = $this->get($this->address($token));
            $post = $this->post($this->address($token));
            $get->assertNotFound()->assertSee('This link does not work anymore.')
                ->assertSee('To stop the e-mails, sign in and choose "No e-mail" for each search in your', false);
            $post->assertNotFound();
            $this->assertThreeHeaders($get);
            $this->assertThreeHeaders($post);
            $pages[$name.' GET'] = $get->getContent();
            $pages[$name.' POST'] = $post->getContent();
        }
        $this->assertCount(1, array_unique($pages), 'All failures are byte for byte the same page.');
        $this->assertSame('week', array_values($this->state($this->member))[0][0], 'An expired link stops nothing.');
        $this->assertSame('week', array_values($this->state($ended))[0][0], 'An ended member stops nothing.');

        // 180 days minus one second still works; the day before it is the boundary.
        $this->get($this->address($edge))->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00:02', 'UTC'));
        $this->get($this->address($edge))->assertNotFound();
    }

    public function test_a_token_of_an_ended_membership_is_gone(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');
        $this->get($this->address($token))->assertOk();

        app(AnonymizeMember::class)($this->member, now());

        $this->assertSame(0, DB::table('digest_stop_links')->where('user_id', $this->member->id)->count());
        $this->get($this->address($token))->assertNotFound();
        $this->post($this->address($token))->assertNotFound();
    }

    public function test_a_wrong_shape_is_the_normal_404_and_put_delete_are_405(): void
    {
        $token = DigestStopLink::issue($this->member);

        foreach ([substr($token, 0, 47), $token.'a', substr($token, 0, 47).'.'] as $wrong) {
            foreach (['get', 'post'] as $method) {
                $response = $this->{$method}($this->address($wrong))->assertNotFound()->assertSee('Page not found');
                $this->assertThreeHeaders($response);
            }
        }
        foreach (['put', 'delete', 'patch'] as $method) {
            $this->assertThreeHeaders($this->{$method}($this->address($token))->assertStatus(405));
        }
    }

    // Who the stop is for

    public function test_a_signed_in_member_using_another_members_token_changes_only_the_token_owners_rows(): void
    {
        $token = DigestStopLink::issue($this->member);
        $mine = $this->search($this->member, 'stress');
        $theirs = $this->search($this->other, 'stress');
        $theirsBefore = $this->state($this->other);

        $this->actingAs($this->other)->post($this->address($token))->assertOk();

        $this->assertSame('none', $this->state($this->member)[$mine][0]);
        $this->assertSame($theirsBefore, $this->state($this->other));
        $this->assertSame('week', $this->state($this->other)[$theirs][0]);
    }

    public function test_a_browser_with_a_session_cookie_gets_the_guest_page(): void
    {
        config(['session.driver' => 'database']);
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');
        $theirs = $this->search($this->other, 'stress');

        // A real sign-in of the other member through the database session driver, and the cookie it sets, sent back as a browser does.
        $signIn = $this->post('/members/sign-in', ['email' => $this->other->email, 'password' => 'password'])->assertRedirect();
        $name = config('session.cookie');
        $cookie = $signIn->getCookie($name, false)?->getValue();
        $this->assertNotNull($cookie);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->other->id)->count());

        // Control: the cookie really signs that member in on a page that has a session.
        $this->withUnencryptedCookie($name, $cookie)->get('/members/profile')->assertOk();

        $anonymous = $this->get($this->address($token))->assertOk()->getContent();
        $withCookie = $this->withUnencryptedCookie($name, $cookie)->get($this->address($token))->assertOk()->getContent();
        $this->assertSame($anonymous, $withCookie);
        $this->assertStringNotContainsString('Jonas', $withCookie);

        $stopped = $this->post($this->address($token))->getContent();
        $this->assertSame($stopped, $this->withUnencryptedCookie($name, $cookie)->post($this->address($token))->getContent());
        $this->assertSame('week', $this->state($this->other)[$theirs][0]);
    }

    // No session, no cookie

    public function test_no_set_cookie_and_no_session_row_on_get_post_404_and_429(): void
    {
        config(['session.driver' => 'database']);
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');

        // Control: a page with a session writes a row, so the checks below can fail.
        $control = $this->get('/');
        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertNotSame([], $control->headers->getCookies());
        DB::table('sessions')->delete();

        $responses = [
            $this->get($this->address($token)),
            $this->post($this->address($token)),
            $this->get($this->address(str_repeat('b', 48))),
            $this->post($this->address(str_repeat('b', 48))),
            $this->get($this->address('short')),
        ];
        foreach (range(1, 31) as $i) {
            $last = $this->get($this->address(str_repeat('c', 48)));
        }
        $responses[] = $last;
        $this->assertSame(429, $last->getStatusCode());

        foreach ($responses as $response) {
            $this->assertSame([], $response->headers->getCookies());
            $this->assertNull($response->headers->get('Set-Cookie'));
        }
        $this->assertSame(0, DB::table('sessions')->count());
    }

    // Headers and limit

    public function test_the_three_headers_on_the_page_the_post_the_404_and_the_429(): void
    {
        $token = DigestStopLink::issue($this->member);

        $this->assertThreeHeaders($this->get($this->address($token))->assertOk());
        $this->assertThreeHeaders($this->post($this->address($token))->assertOk());
        $this->assertThreeHeaders($this->get($this->address(str_repeat('a', 48)))->assertNotFound());

        RateLimiter::clear('x');
        foreach (range(1, 31) as $i) {
            $limited = $this->get($this->address(str_repeat('a', 48)));
        }
        $limited->assertStatus(429);
        $this->assertThreeHeaders($limited);
    }

    public function test_x_robots_tag_also_on_live(): void
    {
        $this->app->instance('env', 'production');
        $token = DigestStopLink::issue($this->member);

        $this->get($this->address($token))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get($this->address(str_repeat('a', 48)))->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // Control: an ordinary page on the live site has none.
        $this->get('/')->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_the_limit_counts_get_and_post_together_per_network_and_answers_429(): void
    {
        $token = DigestStopLink::issue($this->member);

        foreach (range(1, 15) as $i) {
            $this->get($this->address($token))->assertOk();
            $this->post($this->address($token))->assertOk();
        }
        $this->get($this->address($token))->assertStatus(429);
        $this->post($this->address($token))->assertStatus(429);

        // Another network has its own count.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get($this->address($token))->assertOk();
        // After a minute it works again.
        $this->travel(61)->seconds();
        $this->get($this->address($token))->assertOk();
    }

    // What the answers hold

    public function test_no_name_address_or_search_label_in_any_answer(): void
    {
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'secretword burnout');

        $pages = [
            $this->get($this->address($token))->getContent(),
            $this->post($this->address($token))->getContent(),
            $this->get($this->address(str_repeat('a', 48)))->getContent(),
        ];
        foreach ($pages as $html) {
            foreach (['Maja', 'Zeller', 'maja.zeller', 'example.test', 'secretword', 'burnout', 'Jonas'] as $never) {
                $this->assertStringNotContainsString($never, $html);
            }
        }
    }

    public function test_the_token_and_its_hash_are_not_in_the_log_the_cache_or_the_database_except_token_hash(): void
    {
        config(['session.driver' => 'database', 'cache.default' => 'database']);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $token = DigestStopLink::issue($this->member);
        $this->search($this->member, 'stress');

        $this->get($this->address($token));
        $this->post($this->address($token));
        $this->get($this->address(str_repeat('a', 48)));

        $needles = [$token, hash('sha256', $token)];
        $scanned = 0;
        foreach (['cache', 'cache_locks', 'sessions', 'jobs', 'failed_jobs', 'saved_searches', 'users', 'content_log'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $scanned++;
                foreach ($needles as $needle) {
                    $this->assertStringNotContainsString($needle, json_encode($row), $table);
                }
            }
        }
        $this->assertGreaterThan(0, $scanned, 'The scan saw rows.');
        // The array store the limiter really uses.
        $store = app('cache')->store('array')->getStore();
        $storage = (new \ReflectionProperty($store, 'storage'))->getValue($store);
        $this->assertNotSame([], $storage, 'The limiter wrote something, so the scan can fail.');
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, serialize($storage));
            foreach ($logged as $line) {
                $this->assertStringNotContainsString($needle, $line);
            }
        }
        // Only the hash column holds the hash.
        $this->assertSame(1, DB::table('digest_stop_links')->where('token_hash', hash('sha256', $token))->count());
    }

    public function test_stop_all_locks_the_member_row_before_it_changes_a_search(): void
    {
        $this->search($this->member, 'stress');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->assertSame(1, app(SavedSearches::class)->stopAll($this->member));

        $users = collect($queries)->search(fn ($sql) => str_contains($sql, 'users') && str_starts_with($sql, 'select'));
        $update = collect($queries)->search(fn ($sql) => str_contains($sql, 'saved_searches') && str_starts_with($sql, 'update'));
        $this->assertNotFalse($users);
        $this->assertNotFalse($update);
        $this->assertLessThan($update, $users);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $queries[$users]);
        }
        // An ended member and an unknown one: null, nothing changed.
        $ended = User::factory()->create(['membership_ended_at' => '2027-01-01 00:00:00']);
        $this->search($ended, 'stress');
        $this->assertNull(app(SavedSearches::class)->stopAll($ended));
        $this->assertSame('week', array_values($this->state($ended))[0][0]);
    }

    // "Download my data"

    public function test_download_my_data_lists_the_days_a_saved_search_email_was_sent_and_never_a_link(): void
    {
        $first = DigestStopLink::issue($this->member);
        $second = DigestStopLink::issue($this->member);
        $theirs = DigestStopLink::issue($this->other);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $first))->update(['created_at' => '2027-01-05 23:59:59']);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $second))->update(['created_at' => '2027-01-12 00:00:00']);
        DB::table('digest_stop_links')->insert(['user_id' => $this->member->id, 'token_hash' => str_repeat('d', 64), 'created_at' => '2027-01-12 09:00:00']);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $theirs))->update(['created_at' => '2027-01-20 10:00:00']);

        $response = $this->actingAs($this->member)->get('/members/profile/data')->assertOk();

        $this->assertSame(['2027-01-05', '2027-01-12'], $response->json('saved_search_emails_sent_on'));
        $raw = $response->getContent();
        foreach ([$first, $second, $theirs, hash('sha256', $first), str_repeat('d', 64), '2027-01-20', 'stop-emails'] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
        // The other member sees only their own day.
        $this->assertSame(['2027-01-20'], $this->actingAs($this->other)->get('/members/profile/data')->json('saved_search_emails_sent_on'));
        DB::table('digest_stop_links')->delete();
        $this->assertSame([], $this->actingAs($this->member)->get('/members/profile/data')->json('saved_search_emails_sent_on'));
    }

    protected function tearDown(): void
    {
        File::delete($this->recordFile());
        parent::tearDown();
    }
}
