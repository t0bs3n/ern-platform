<?php

namespace Tests\Feature\Press;

use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use App\Press\FeedParser;
use App\Press\ParseResult;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\CollectsPress;
use Tests\TestCase;

/** R6-03: `ern:fetch-press`, from the feed to the stored headline. */
class FetchPressCommandTest extends TestCase
{
    use CollectsPress;
    use RefreshDatabase;

    private const A = 'press-a.example.org';

    private const B = 'press-b.example.org';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPress();
    }

    protected function tearDown(): void
    {
        $this->tearDownPress();
        parent::tearDown();
    }

    private function run_(): string
    {
        $this->assertSame(0, Artisan::call('ern:fetch-press'));

        return Artisan::output();
    }

    private function feedOf(int $count, string $host = self::A, string $prefix = 'Item'): string
    {
        $items = '';
        for ($i = 1; $i <= $count; $i++) {
            $items .= "<item><title>$prefix $i</title><link>https://$host/n/$i</link><guid>g$i</guid><pubDate>Tue, 19 Jan 2027 10:00:00 +0000</pubDate></item>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>x</title>'.$items.'</channel></rss>';
    }

    public function test_rss_and_atom_sources_store_waiting_rows(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->feedAnswers(self::B, $this->fixture('atom.xml', self::B));

        $this->run_();

        $rows = PressItem::query()->where('press_source_id', $a->id)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame('waiting', $rows[0]->status);
        $this->assertSame('Invented league announces a new season', $rows[0]->title);
        $this->assertSame('https://press-a.example.org/news/new-season', $rows[0]->url);
        $this->assertSame('Leagues', $rows[0]->category);
        $this->assertSame('2027-01-19 10:00:00', $rows[0]->published_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-20 06:00:00', $rows[0]->found_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($rows[0]->decided_at);
        $this->assertNull($rows[0]->decided_by);
        $this->assertSame(hash('sha256', 'invented-guid-1'), $rows[0]->guid_hash);
        $this->assertSame(hash('sha256', $rows[0]->url), $rows[0]->url_hash);

        $atom = PressItem::query()->where('press_source_id', $b->id)->orderBy('id')->get();
        $this->assertCount(2, $atom);
        $this->assertSame('Tournaments', $atom[0]->category);

        $fresh = $a->fresh();
        $this->assertNull($fresh->last_problem);
        $this->assertSame(0, $fresh->failures);
        $this->assertNotNull($fresh->last_success_at);
        $this->assertNotNull($fresh->last_fetched_at);
    }

    public function test_nothing_else_of_the_feed_is_stored_in_any_column(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));

        $this->run_();

        $dump = json_encode(PressItem::query()->get()->toArray()).json_encode(PressSource::query()->get()->toArray());
        foreach (['MARKER-', 'marker-', 'Second category', 'Invented Author'] as $marker) {
            $this->assertStringNotContainsString($marker, (string) $dump);
        }
        $this->assertCount(12, array_keys(PressItem::query()->first()->getAttributes()));
    }

    public function test_a_second_run_stores_nothing_twice_and_never_changes_a_row(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();
        $before = PressItem::query()->orderBy('id')->get()->toArray();

        // The same items again, with another title and category, a day later.
        $this->travel(1)->day();
        $changed = str_replace(['Invented league announces a new season', '<category>Leagues</category>'], ['A changed title', '<category>Changed</category>'], $this->fixture('rss.xml', self::A));
        $this->feedAnswers(self::A, $changed);
        $out = $this->run_();

        $this->assertSame($before, PressItem::query()->orderBy('id')->get()->toArray());
        $this->assertStringContainsString('Source '.$a->id.': 0 new, 3 known, 0 skipped.', $out);
        $this->assertSame(3, PressItem::query()->count());
    }

    public function test_a_new_guid_with_the_same_link_is_not_stored_again(): void
    {
        $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();

        // A feed that makes a new id on every fetch.
        $this->feedAnswers(self::A, str_replace(['invented-guid-1', 'invented-guid-2', 'invented-guid-3'], ['new-1', 'new-2', 'new-3'], $this->fixture('rss.xml', self::A)));
        $out = $this->run_();

        $this->assertSame(3, PressItem::query()->count());
        $this->assertStringContainsString('0 new, 3 known', $out);
    }

    public function test_the_same_headline_twice_in_one_feed_is_stored_once(): void
    {
        $this->sourceOn(self::A);
        $item = '<item><title>Twice</title><link>https://press-a.example.org/n/1</link><guid>g1</guid></item>';
        $this->feedAnswers(self::A, '<rss version="2.0"><channel>'.$item.$item.'</channel></rss>');

        $out = $this->run_();

        $this->assertSame(1, PressItem::query()->count());
        $this->assertStringContainsString('1 new, 1 known', $out);
    }

    public function test_at_most_50_items_a_source(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->feedOf(60));

        $out = $this->run_();

        $this->assertSame(50, PressItem::query()->count());
        $this->assertStringContainsString('50 new, 0 known, 10 skipped.', $out);
        $this->assertSame(['Item 1', 'Item 50'], [PressItem::query()->orderBy('id')->first()->title, PressItem::query()->orderByDesc('id')->first()->title]);

        // The rest follows the next day.
        $this->travel(1)->day();
        $this->feedAnswers(self::A, $this->feedOf(60));
        $this->run_();
        $this->assertSame(60, PressItem::query()->count());
    }

    public function test_a_paused_source_is_not_fetched(): void
    {
        $this->sourceOn(self::A, ['status' => PressSource::PAUSED]);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));

        $this->run_();

        Http::assertNothingSent();
        $this->assertSame([], $this->resolver->calls);
        $this->assertSame(0, PressItem::query()->count());
        $this->assertNull(PressSource::query()->first()->last_fetched_at);
    }

    public function test_one_failing_source_leaves_the_others(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $this->feedAnswers(self::A, 'broken', 500);
        $this->feedAnswers(self::B, $this->fixture('rss.xml', self::B));

        $out = $this->run_();

        $this->assertSame('answer-500', $a->fresh()->last_problem);
        $this->assertNull($b->fresh()->last_problem);
        $this->assertSame(3, PressItem::query()->where('press_source_id', $b->id)->count());
        $this->assertStringContainsString('Source '.$a->id.': answer-500', $out);
    }

    public function test_an_exception_in_one_source_is_failed_and_the_run_goes_on(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $this->answers[self::A] = fn () => throw new \LogicException('secret detail 10.1.2.3');
        $this->feedAnswers(self::B, $this->fixture('rss.xml', self::B));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = json_encode([$e->message, $e->context]);
        });

        $out = $this->run_();

        $this->assertSame('failed', $a->fresh()->last_problem);
        $this->assertSame(3, PressItem::query()->where('press_source_id', $b->id)->count());
        $this->assertStringContainsString('Source '.$a->id.': failed', $out);
        $log = implode("\n", $logged);
        $this->assertStringContainsString('LogicException', $log);
        $this->assertStringNotContainsString('secret detail', $log.$out);
        $this->assertStringNotContainsString('10.1.2.3', $log.$out);
    }

    public function test_an_exception_after_the_request_is_failed_with_its_class_only(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->app->instance(FeedParser::class, new class extends FeedParser
        {
            public function parse(string $body, array $allowedHosts, CarbonImmutable $now): ParseResult
            {
                throw new \RuntimeException('parser broke at 10.1.2.3');
            }
        });
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = json_encode([$e->message, $e->context]);
        });

        $out = $this->run_();

        $this->assertSame('failed', $a->fresh()->last_problem);
        $this->assertStringContainsString('RuntimeException', implode("\n", $logged));
        $this->assertStringNotContainsString('10.1.2.3', implode("\n", $logged).$out);
        $this->assertSame(0, PressItem::query()->count());
    }

    public function test_an_address_refused_by_feed_address_is_not_resolved_or_fetched(): void
    {
        $this->resolver->set('press-a.example.org', [self::PUBLIC_V4]);
        $http = $this->makeSource(['feed_url' => 'http://press-a.example.org/feed', 'site_url' => 'https://press-a.example.org']);
        $own = $this->makeSource(['feed_url' => 'https://press-b.example.org/feed', 'site_url' => 'https://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/']);
        $local = $this->makeSource(['feed_url' => 'https://printer.local/feed', 'site_url' => 'https://press-c.example.org']);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));

        $out = $this->run_();

        Http::assertNothingSent();
        $this->assertSame([], $this->resolver->calls);
        foreach ([$http, $own, $local] as $source) {
            $this->assertSame('address-refused', $source->fresh()->last_problem);
            $this->assertStringContainsString('Source '.$source->id.': address-refused', $out);
        }
        $this->assertSame('This address is not allowed.', $http->fresh()->problemSentence());
    }

    public function test_failures_count_once_a_day_and_reset_on_success(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, 'oops', 503);

        $this->run_();
        $this->assertSame(1, $a->fresh()->failures);
        // The same UTC day (an editor pressing "Collect now"): not counted again.
        $this->travel(2)->hours();
        $this->run_();
        $this->assertSame(1, $a->fresh()->failures);
        // The next day: counted.
        $this->travel(1)->day();
        $this->run_();
        $this->assertSame(2, $a->fresh()->failures);
        $this->travel(1)->day();
        $this->run_();
        $this->assertSame(3, $a->fresh()->failures);
        $this->assertSame('answer-503', $a->fresh()->last_problem);

        $this->travel(1)->day();
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();
        $fresh = $a->fresh();
        $this->assertSame(0, $fresh->failures);
        $this->assertNull($fresh->last_problem);
    }

    public function test_failures_stop_at_255(): void
    {
        $a = $this->sourceOn(self::A);
        $a->forceFill(['failures' => 255, 'last_problem' => 'timeout', 'last_fetched_at' => now()->subDay()])->save();
        $this->feedAnswers(self::A, 'oops', 503);

        $this->run_();

        $this->assertSame(255, $a->fresh()->failures);
    }

    public function test_a_parse_failure_keeps_the_old_etag(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A), 200, ['Content-Type' => 'application/rss+xml', 'ETag' => '"v1"', 'Last-Modified' => 'Tue, 19 Jan 2027 09:00:00 GMT']);
        $this->run_();
        $this->assertSame('"v1"', $a->fresh()->etag);

        $this->travel(1)->day();
        $this->feedAnswers(self::A, '<html>not a feed</html>', 200, ['Content-Type' => 'application/rss+xml', 'ETag' => '"v2"', 'Last-Modified' => 'Wed, 20 Jan 2027 09:00:00 GMT']);
        $this->run_();

        $fresh = $a->fresh();
        $this->assertSame('not-a-feed', $fresh->last_problem);
        $this->assertSame('"v1"', $fresh->etag);
        $this->assertSame('Tue, 19 Jan 2027 09:00:00 GMT', $fresh->last_modified);
        $this->assertNotNull($fresh->last_success_at);
    }

    public function test_a_feed_whose_links_all_leave_the_site_is_links_refused(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->feedOf(3, 'tracking.example.net'));

        $this->run_();

        $fresh = $a->fresh();
        $this->assertSame('links-refused', $fresh->last_problem);
        $this->assertSame('The headlines link to another site. Check the website address.', $fresh->problemSentence());
        $this->assertSame(0, PressItem::query()->count());
    }

    public function test_an_empty_feed_is_no_items(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('empty-channel.xml', self::A));

        $this->run_();

        $this->assertSame('no-items', $a->fresh()->last_problem);
    }

    public function test_the_run_stops_after_two_minutes(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $c = $this->sourceOn('press-c.example.org');
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        // The first lookup takes three minutes.
        $this->resolver->onCall = function () {
            Carbon::setTestNow(now()->addMinutes(3));
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(3));
            $this->resolver->onCall = null;
        };

        $out = $this->run_();

        $this->assertSame(3, PressItem::query()->where('press_source_id', $a->id)->count());
        $this->assertStringContainsString('Source '.$b->id.': not reached in this run.', $out);
        $this->assertStringContainsString('Source '.$c->id.': not reached in this run.', $out);
        $this->assertNull($b->fresh()->last_fetched_at);
        $this->assertNull($c->fresh()->last_fetched_at);
        $this->assertSame([self::A], $this->resolver->calls);
    }

    public function test_output_and_log_hold_ids_and_words_only(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $c = $this->sourceOn('press-c.example.org');
        $this->resolver->set(self::B, ['127.0.0.1']);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->feedAnswers('press-c.example.org', 'x', 500);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = json_encode([$e->level, $e->message, $e->context]);
        });

        $out = $this->run_();

        $everything = $out."\n".implode("\n", $logged);
        foreach (['example.org', 'https://', '127.0.0.1', 'Invented', self::PUBLIC_V4, 'press-'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $everything, $forbidden);
        }
        $this->assertCount(2, $logged);
        $this->assertStringContainsString('"source":'.$b->id.',"problem":"address-refused"', $logged[0]);
        $this->assertStringContainsString('"source":'.$c->id.',"problem":"answer-500"', $logged[1]);
    }

    public function test_it_is_scheduled_daily_at_0530_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:fetch-press'));

        $this->assertNotNull($event);
        $this->assertSame('30 5 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt);
    }

    public function test_updating_status_keeps_published_at(): void
    {
        $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();
        $item = PressItem::query()->orderBy('id')->first();
        $published = $item->published_at->toDateTimeString();
        $found = $item->found_at->toDateTimeString();

        $this->travel(3)->days();
        $item->forceFill(['status' => PressItem::SHOWN, 'decided_at' => now()])->save();

        $fresh = $item->fresh();
        $this->assertSame($published, $fresh->published_at->toDateTimeString());
        $this->assertSame($found, $fresh->found_at->toDateTimeString());
        $this->assertSame('shown', $fresh->status);
    }

    public function test_removing_a_source_deletes_its_headlines(): void
    {
        $a = $this->sourceOn(self::A);
        $b = $this->sourceOn(self::B);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->feedAnswers(self::B, $this->fixture('atom.xml', self::B));
        $this->run_();
        $this->assertSame(5, PressItem::query()->count());

        $editor = User::factory()->withRoles(Role::Editor)->create();
        $this->actingAs($editor)->delete(route('admin.content.press.sources.destroy', $a))->assertRedirect();

        $this->assertSame(0, PressItem::query()->where('press_source_id', $a->id)->count());
        $this->assertSame(2, PressItem::query()->count());
    }

    public function test_ending_a_membership_keeps_decided_by(): void
    {
        $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();
        $editor = User::factory()->create();
        $item = PressItem::query()->first();
        $item->forceFill(['status' => PressItem::SHOWN, 'decided_by' => $editor->id, 'decided_at' => now()])->save();

        app(AnonymizeMember::class)($editor, now());

        $this->assertSame($editor->id, $item->fresh()->decided_by);
        $this->assertSame('keep', AnonymizeMember::REFERENCES['press_items.decided_by']);
    }

    public function test_the_lock_of_a_source_is_released_after_the_run(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $this->run_();

        $lock = Cache::lock('press-fetch:'.$a->id, 5);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_a_source_that_is_being_collected_is_skipped_by_the_command(): void
    {
        $a = $this->sourceOn(self::A);
        $this->feedAnswers(self::A, $this->fixture('rss.xml', self::A));
        $lock = Cache::lock('press-fetch:'.$a->id, 60);
        $this->assertTrue($lock->get());

        $out = $this->run_();

        Http::assertNothingSent();
        $this->assertSame(0, PressItem::query()->count());
        $this->assertNull($a->fresh()->last_fetched_at);
        $this->assertStringContainsString('Source '.$a->id.': busy.', $out);
    }

    public function test_headlines_left_over_are_collected_the_next_day_although_the_feed_did_not_change(): void
    {
        $a = $this->sourceOn(self::A);
        $body = $this->feedOf(60);
        // Like a real server: 304 when it is asked with the mark it gave.
        $this->answers[self::A] = fn (Request $request) => $request->hasHeader('If-None-Match', '"v1"')
            ? Http::response('', 304) : Http::response($body, 200, ['Content-Type' => 'application/rss+xml', 'ETag' => '"v1"']);

        $this->run_();
        $this->assertSame(50, PressItem::query()->count());
        $this->assertNull($a->fresh()->etag);

        $this->travel(1)->day();
        $this->run_();
        $this->assertSame(60, PressItem::query()->count());
        $this->assertSame('"v1"', $a->fresh()->etag);
    }
}
