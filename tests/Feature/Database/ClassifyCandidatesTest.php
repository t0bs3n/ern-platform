<?php

namespace Tests\Feature\Database;

use App\Database\Classifier;
use App\Database\ClassifierStatus;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** R2-18: the article check. A fake key and a fake answer; no request leaves the test. */
class ClassifyCandidatesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-key-not-real-7f3a';

    private function on(): void
    {
        config(['services.anthropic.key' => self::KEY, 'services.anthropic.daily_limit' => 200, 'services.anthropic.model' => 'claude-haiku-5-5']);
    }

    /** @return array<string, mixed> */
    private static function answer(string $text, string $stop = 'end_turn'): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop];
    }

    /** @param  list<string>  $topics */
    private static function good(array $topics = ['mental-health'], bool $esports = true): string
    {
        return json_encode(['esports' => $esports, 'topics' => $topics, 'reason' => 'About players.']);
    }

    private function candidate(array $attributes = []): PublicationCandidate
    {
        return PublicationCandidate::factory()->create($attributes);
    }

    public function test_off_without_key_sends_nothing(): void
    {
        Http::fake();
        $this->candidate();
        Events::listen(MessageLogged::class, fn () => $this->fail('Nothing may be logged.'));

        foreach ([null, '', '   '] as $key) {
            config(['services.anthropic.key' => $key]);
            $this->artisan('ern:classify-candidates')->expectsOutput('The article check is off: no key is configured.')->assertSuccessful();
        }

        Http::assertNothingSent();
        $this->assertSame(0, SystemValue::query()->where('key', 'like', 'classifier.%')->count());
        $this->assertNull(PublicationCandidate::query()->first()->classified_at);
    }

    public function test_schedule_skips_when_off_and_runs_hourly_without_overlap(): void
    {
        $find = fn () => collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains($e->command, 'ern:classify-candidates'));

        config(['services.anthropic.key' => '']);
        $this->assertNotNull($find());
        $this->assertFalse($find()->filtersPass($this->app));

        $this->on();
        $this->assertTrue($find()->filtersPass($this->app));
        $this->assertSame('0 * * * *', $find()->expression);
        $this->assertTrue($find()->withoutOverlapping);
        $this->assertSame(30, $find()->expiresAt);
    }

    public function test_a_valid_answer_is_stored_and_the_status_stays(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good(['mental-health', 'toxicity', 'education', 'integrity'])))]);
        $c = $this->candidate();

        $this->artisan('ern:classify-candidates')->expectsOutput('Checked 1 articles: 1 esports, 0 probably not, 0 failed.')->assertSuccessful();

        $c->refresh();
        $this->assertTrue($c->esports);
        $this->assertSame('mental-health;toxicity;education', $c->suggested_topics);
        $this->assertSame(['mental-health', 'toxicity', 'education'], $c->suggestedTopics());
        $this->assertNull($c->suggested_topic);
        $this->assertSame('About players.', $c->classifier_note);
        $this->assertNotNull($c->classified_at);
        $this->assertSame(1, $c->classify_attempts);
        $this->assertSame(PublicationCandidate::NEW, $c->status);
        $this->assertSame(1, ClassifierStatus::callsToday());
    }

    public function test_not_esports_stores_no_topic(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good(['mental-health'], false)))]);
        $c = $this->candidate();

        $this->artisan('ern:classify-candidates')->expectsOutput('Checked 1 articles: 0 esports, 1 probably not, 0 failed.');

        $c->refresh();
        $this->assertFalse($c->esports);
        $this->assertNull($c->suggested_topics);
        $this->assertSame([], $c->suggestedTopics());
    }

    public function test_an_answer_in_a_code_fence_and_in_capitals(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer("```json\n".self::good(['TOXICITY'])."\n```"))]);
        $c = $this->candidate();
        $this->artisan('ern:classify-candidates');
        $this->assertSame('toxicity', $c->refresh()->suggested_topics);
    }

    public function test_an_unknown_topic_is_dropped_and_the_reason_is_cut(): void
    {
        $this->on();
        $reason = "one\x07 ".implode(' ', array_fill(0, 40, 'word'));
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(json_encode(['esports' => true, 'topics' => ['cooking'], 'reason' => $reason])))]);
        $c = $this->candidate();
        $this->artisan('ern:classify-candidates');
        $c->refresh();
        $this->assertTrue($c->esports);
        $this->assertNull($c->suggested_topics);
        $this->assertSame(20, count(explode(' ', $c->classifier_note)));
        $this->assertStringNotContainsString("\x07", $c->classifier_note);
    }

    public function test_a_wrong_shape_counts_an_attempt_and_goes_on(): void
    {
        $this->on();
        $first = $this->candidate(['found_at' => now()->subDays(2)]);
        $second = $this->candidate(['found_at' => now()->subDay()]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(self::answer('I think so.'))
            ->push(self::answer(self::good()))]);

        $this->artisan('ern:classify-candidates')->expectsOutput('Checked 2 articles: 1 esports, 0 probably not, 1 failed.');

        $first->refresh();
        $this->assertSame(1, $first->classify_attempts);
        $this->assertNull($first->classified_at);
        $this->assertNull($first->esports);
        $this->assertNotNull($second->refresh()->classified_at);
    }

    public function test_other_wrong_answers_count_an_attempt(): void
    {
        $this->on();
        $bodies = [
            self::answer(self::good(), 'max_tokens'),
            self::answer('{"esports": true, "topic": "Psychology", "reason": "The form of before R9-06."}'),
            ['content' => [], 'stop_reason' => 'end_turn'],
            ['content' => [['type' => 'tool_use']], 'stop_reason' => 'end_turn'],
            ['unexpected' => true],
        ];
        foreach ($bodies as $body) {
            $c = $this->candidate();
            Http::fake(['api.anthropic.com/*' => Http::response($body)]);
            $this->artisan('ern:classify-candidates');
            $c->refresh();
            $this->assertSame(1, $c->classify_attempts);
            $this->assertNull($c->classified_at);
            $c->delete();
        }
        Http::fake(['api.anthropic.com/*' => Http::response('not json at all', 200)]);
        $c = $this->candidate();
        $this->artisan('ern:classify-candidates');
        $this->assertSame(1, $c->refresh()->classify_attempts);
        $c->delete();
        foreach ([413, 422] as $status) {
            $c = $this->candidate();
            Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], $status)]);
            $this->artisan('ern:classify-candidates');
            $this->assertSame(1, $c->refresh()->classify_attempts, (string) $status);
            $c->delete();
        }
    }

    public function test_three_failed_attempts_then_the_article_is_skipped(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer('nope'))]);
        $c = $this->candidate();

        foreach (range(1, 3) as $i) {
            $this->artisan('ern:classify-candidates');
        }
        $this->assertSame(3, $c->refresh()->classify_attempts);
        Http::assertSentCount(3);

        $this->artisan('ern:classify-candidates');
        Http::assertSentCount(3);
        $this->assertNull($c->refresh()->classified_at);
    }

    public function test_429_and_529_stop_the_run_without_an_attempt(): void
    {
        $this->on();
        foreach ([429, 529] as $status) {
            $a = $this->candidate(['found_at' => now()->subDays(2)]);
            $b = $this->candidate(['found_at' => now()->subDay()]);
            Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'busy'], $status)]);

            $this->artisan('ern:classify-candidates')->expectsOutput(Classifier::E_WAIT);

            Http::assertSentCount(1);
            $this->assertSame(0, $a->refresh()->classify_attempts);
            $this->assertSame(0, $b->refresh()->classify_attempts);
            $this->assertSame(Classifier::E_WAIT, ClassifierStatus::lastError());
            $a->delete();
            $b->delete();
            Http::fake();
        }
    }

    public function test_a_server_error_counts_an_attempt_and_stops_the_run(): void
    {
        $this->on();
        $a = $this->candidate(['found_at' => now()->subDays(2)]);
        $b = $this->candidate(['found_at' => now()->subDay()]);
        Http::fake(['api.anthropic.com/*' => Http::response('boom', 500)]);

        $this->artisan('ern:classify-candidates')->expectsOutput('The article check answered with error 500.');

        Http::assertSentCount(1);
        $this->assertSame(1, $a->refresh()->classify_attempts);
        $this->assertSame(0, $b->refresh()->classify_attempts);
        $this->assertSame('The article check answered with error 500.', ClassifierStatus::lastError());
    }

    public function test_a_timeout_counts_an_attempt_and_stops_the_run(): void
    {
        $this->on();
        $a = $this->candidate(['found_at' => now()->subDays(2)]);
        $b = $this->candidate(['found_at' => now()->subDay()]);
        Http::fake(['api.anthropic.com/*' => Http::failedConnection()]);

        $this->artisan('ern:classify-candidates')->expectsOutput(Classifier::E_TIMEOUT);

        Http::assertSentCount(1);
        $this->assertSame(1, $a->refresh()->classify_attempts);
        $this->assertSame(0, $b->refresh()->classify_attempts);
        $this->assertSame(Classifier::E_TIMEOUT, ClassifierStatus::lastError());
    }

    public function test_a_refused_key_stops_the_run_and_shows_the_fixed_text(): void
    {
        $this->on();
        $a = $this->candidate();
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'bad key '.self::KEY]], 401)]);

        $this->artisan('ern:classify-candidates')->expectsOutput(Classifier::E_KEY);

        $this->assertSame(0, $a->refresh()->classify_attempts);
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->actingAs($lead)->get('/admin/database/queue')->assertOk()
            ->assertSee('Last problem: The key was refused. Check ANTHROPIC_API_KEY in the server&#039;s settings.', false);
    }

    public function test_a_good_answer_clears_the_last_problem(): void
    {
        $this->on();
        ClassifierStatus::setError(Classifier::E_WAIT);
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        $this->candidate();
        $this->artisan('ern:classify-candidates');
        $this->assertNull(ClassifierStatus::lastError());
    }

    public function test_at_most_20_per_run(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        PublicationCandidate::factory()->count(25)->create();

        $this->artisan('ern:classify-candidates');

        Http::assertSentCount(20);
        $this->assertSame(5, PublicationCandidate::query()->whereNull('classified_at')->count());
    }

    public function test_the_daily_limit_counts_requests_and_resets_next_day(): void
    {
        $this->on();
        config(['services.anthropic.daily_limit' => 3]);
        CarbonImmutable::setTestNow('2026-12-08 10:00:00');
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        PublicationCandidate::factory()->count(6)->create();

        $this->artisan('ern:classify-candidates');
        Http::assertSentCount(3);
        $this->assertSame(3, ClassifierStatus::callsToday());

        $this->artisan('ern:classify-candidates')->expectsOutput('The daily limit of 3 checks is reached.')->assertSuccessful();
        Http::assertSentCount(3);

        CarbonImmutable::setTestNow('2026-12-09 00:05:00');
        $this->assertSame(0, ClassifierStatus::callsToday());
        $this->artisan('ern:classify-candidates');
        Http::assertSentCount(6);
        CarbonImmutable::setTestNow();
    }

    public function test_a_failed_request_also_counts_against_the_daily_limit(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response('boom', 500)]);
        $this->candidate();
        $this->artisan('ern:classify-candidates');
        $this->assertSame(1, ClassifierStatus::callsToday());
    }

    public function test_a_daily_limit_of_zero_sends_nothing(): void
    {
        $this->on();
        config(['services.anthropic.daily_limit' => 0]);
        Http::fake();
        $this->candidate();
        $this->artisan('ern:classify-candidates')->expectsOutput('The daily limit of 0 checks is reached.')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_the_daily_limit_is_read_from_the_environment_and_zero_stays_zero(): void
    {
        $read = function (?string $value): int {
            foreach (['putenv', 'server', 'env'] as $where) {
                match ($where) {
                    'putenv' => putenv($value === null ? 'ERN_CLASSIFIER_DAILY_LIMIT' : 'ERN_CLASSIFIER_DAILY_LIMIT='.$value),
                    'server' => $value === null ? $_SERVER = array_diff_key($_SERVER, ['ERN_CLASSIFIER_DAILY_LIMIT' => 1]) : $_SERVER['ERN_CLASSIFIER_DAILY_LIMIT'] = $value,
                    'env' => $value === null ? $_ENV = array_diff_key($_ENV, ['ERN_CLASSIFIER_DAILY_LIMIT' => 1]) : $_ENV['ERN_CLASSIFIER_DAILY_LIMIT'] = $value,
                };
            }

            return (require base_path('config/services.php'))['anthropic']['daily_limit'];
        };

        try {
            $this->assertSame(0, $read('0'));
            $this->assertSame(50, $read('50'));
            $this->assertSame(200, $read(''));
            $this->assertSame(200, $read(null));
        } finally {
            $read(null);
        }
    }

    public function test_a_run_that_sends_nothing_keeps_the_last_problem(): void
    {
        $this->on();
        Http::fake();
        ClassifierStatus::setError(Classifier::E_KEY);
        $this->artisan('ern:classify-candidates')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(Classifier::E_KEY, ClassifierStatus::lastError());
    }

    public function test_a_404_stops_the_run_and_counts_no_attempt(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'model not found']], 404)]);
        PublicationCandidate::factory()->count(3)->create();
        $this->artisan('ern:classify-candidates')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(0, (int) PublicationCandidate::query()->sum('classify_attempts'));
        $this->assertSame('The article check answered with error 404.', ClassifierStatus::lastError());
    }

    public function test_the_run_stops_after_three_minutes(): void
    {
        $this->on();
        CarbonImmutable::setTestNow('2026-12-08 10:00:00');
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(70));

            return Http::response(self::answer(self::good()));
        });
        PublicationCandidate::factory()->count(10)->create();

        $this->artisan('ern:classify-candidates');

        $this->assertSame(3, $calls);
        $this->assertSame(7, PublicationCandidate::query()->whereNull('classified_at')->count());
        CarbonImmutable::setTestNow();
    }

    public function test_only_new_unclassified_articles_are_picked(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        $this->candidate(['status' => PublicationCandidate::REJECTED]);
        $this->candidate(['status' => PublicationCandidate::PUBLISHED]);
        $this->candidate(['classified_at' => now(), 'esports' => true]);
        $this->candidate(['classify_attempts' => 3]);
        $open = $this->candidate();

        $this->artisan('ern:classify-candidates');

        Http::assertSentCount(1);
        $this->assertNotNull($open->refresh()->classified_at);
    }

    public function test_an_article_decided_meanwhile_is_not_overwritten(): void
    {
        $this->on();
        $c = $this->candidate();
        Http::fake(function () use ($c) {
            PublicationCandidate::query()->whereKey($c->id)->update(['status' => PublicationCandidate::REJECTED]);

            return Http::response(self::answer(self::good()));
        });

        $this->artisan('ern:classify-candidates');

        $c->refresh();
        $this->assertSame(PublicationCandidate::REJECTED, $c->status);
        $this->assertNull($c->esports);
        $this->assertNull($c->classified_at);
    }

    public function test_the_check_never_changes_status_or_creates_an_entry(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        $c = $this->candidate();
        $before = $c->only(['status', 'publication_id', 'decided_by', 'decided_at', 'title', 'doi']);

        $this->artisan('ern:classify-candidates');

        $this->assertSame($before, $c->refresh()->only(['status', 'publication_id', 'decided_by', 'decided_at', 'title', 'doi']));
        $this->assertSame(0, Publication::query()->count());
    }

    public function test_the_request_holds_only_the_title_and_the_abstract(): void
    {
        $this->on();
        $member = User::factory()->create(['first_name' => 'Zetaname', 'last_name' => 'Invented', 'email' => 'zeta.member@example.test']);
        $c = $this->candidate([
            'title' => 'T '.str_repeat('t', 1200),
            'abstract' => str_repeat('a', 4500),
            'venue' => 'Venue Marker Journal (example)',
            'authors' => 'Authorname, Q.',
            'doi' => '10.9998/marker.doi',
            'url' => 'https://example.test/marker-url',
            'decided_by' => $member->id,
        ]);
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);

        $this->artisan('ern:classify-candidates');

        Http::assertSent(function (Request $request) {
            $body = $request->data();
            $keys = array_keys($body);
            sort($keys);
            // No temperature: the model refuses it (R1-83).
            $this->assertSame(['max_tokens', 'messages', 'model', 'output_config', 'system'], $keys);
            $this->assertSame(['effort' => 'low'], $body['output_config']);
            $this->assertGreaterThanOrEqual(1024, $body['max_tokens'], 'Thinking counts here too.');
            $this->assertSame('claude-haiku-5-5', $body['model']);
            $this->assertSame(Classifier::system(), $body['system']);
            $this->assertCount(1, $body['messages']);
            $this->assertSame('user', $body['messages'][0]['role']);
            $user = json_decode($body['messages'][0]['content'], true);
            $this->assertSame(['title', 'abstract'], array_keys($user));
            $this->assertSame(1000, mb_strlen($user['title']));
            $this->assertSame(4000, mb_strlen($user['abstract']));
            $this->assertSame('https://api.anthropic.com/v1/messages', $request->url());
            $this->assertSame(self::KEY, $request->header('x-api-key')[0]);
            $this->assertSame('2023-06-01', $request->header('anthropic-version')[0]);
            $this->assertSame([], $request->header('User-Agent') === [] ? [] : array_filter($request->header('User-Agent'), fn ($v) => str_contains($v, '@')));

            $all = json_encode($body).json_encode($request->headers());
            foreach (['Venue Marker', 'Authorname', '10.9998/marker.doi', 'marker-url', 'Zetaname', 'zeta.member@example.test'] as $secret) {
                $this->assertStringNotContainsString($secret, $all);
            }
            // The key is only in its own header.
            $this->assertStringNotContainsString(self::KEY, json_encode($body));

            return true;
        });
    }

    public function test_a_missing_abstract_is_sent_as_an_empty_text(): void
    {
        $this->on();
        Http::fake(['api.anthropic.com/*' => Http::response(self::answer(self::good()))]);
        $this->candidate(['abstract' => null]);
        $this->artisan('ern:classify-candidates');
        Http::assertSent(fn (Request $r) => json_decode($r->data()['messages'][0]['content'], true)['abstract'] === '');
    }

    public function test_the_key_never_reaches_output_logs_values_or_the_page(): void
    {
        $this->on();
        $logged = [];
        Events::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->candidate(['found_at' => now()->subDays(3)]);
        $this->candidate(['found_at' => now()->subDays(2)]);

        foreach ([
            fn () => throw new ConnectionException('cURL error with header x-api-key: '.self::KEY),
            fn () => Http::response(['error' => ['message' => 'invalid x-api-key '.self::KEY]], 401),
        ] as $reply) {
            Http::fake(['api.anthropic.com/*' => $reply]);
            $this->artisan('ern:classify-candidates')->doesntExpectOutputToContain(self::KEY);
            PublicationCandidate::query()->update(['classify_attempts' => 0]);
        }

        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(self::KEY, implode("\n", $logged));
        $this->assertStringNotContainsString(self::KEY, SystemValue::query()->get()->toJson());
        $this->assertStringNotContainsString(self::KEY, PublicationCandidate::query()->get()->toJson());
        $page = $this->actingAs($lead)->get('/admin/database/queue')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::KEY, $page);
    }

    /** R1-83: the same for every article, so no article may lose one of its three attempts. */
    public function test_a_refused_request_or_an_unpaid_bill_stops_the_run_and_counts_no_attempt(): void
    {
        $this->on();
        foreach ([400, 402] as $status) {
            Http::swap(new Factory);
            Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'secret detail']], $status)]);
            PublicationCandidate::query()->delete();
            PublicationCandidate::factory()->count(3)->create();

            $this->artisan('ern:classify-candidates')->assertSuccessful();

            Http::assertSentCount(1);
            $this->assertSame(0, (int) PublicationCandidate::query()->sum('classify_attempts'));
            $this->assertSame('The article check answered with error '.$status.'.', ClassifierStatus::lastError());
        }
    }

    public function test_an_answer_that_begins_with_thinking_is_read(): void
    {
        $this->on();
        $answer = self::answer(self::good());
        array_unshift($answer['content'], ['type' => 'thinking', 'thinking' => '', 'signature' => 'x']);
        Http::fake(['api.anthropic.com/*' => Http::response($answer)]);
        $candidate = $this->candidate();

        $this->artisan('ern:classify-candidates');

        $this->assertTrue((bool) $candidate->refresh()->esports);
        $this->assertNotNull($candidate->classified_at);
    }
}
