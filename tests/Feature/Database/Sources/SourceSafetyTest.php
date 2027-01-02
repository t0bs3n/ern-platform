<?php

namespace Tests\Feature\Database\Sources;

use App\Database\Sources\Crossref;
use App\Database\Sources\OpenAlex;
use App\Database\Sources\PubMed;
use App\Database\Sources\Source;
use App\Database\Sources\SourceError;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

/** R2-15: how all three sources behave when the other side is slow, busy, broken or down. */
class SourceSafetyTest extends SourceTestCase
{
    private const KEY = 'test-key-123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sources.openalex_key' => self::KEY, 'services.sources.ncbi_key' => self::KEY]);
    }

    /** @return array<string, array{class-string<Source>, string}> */
    public static function sources(): array
    {
        return [
            'Crossref' => [Crossref::class, 'crossref-works-last.json'],
            'OpenAlex' => [OpenAlex::class, 'openalex-works-last.json'],
            'PubMed' => [PubMed::class, 'pubmed-esearch.json'],
        ];
    }

    /** @param  class-string<Source>  $class */
    private function ask(string $class): array
    {
        return $this->all((new $class)->findSince(CarbonImmutable::parse('2026-11-01'), ['esports']));
    }

    /** For PubMed only the first request (the search) is answered by the sequence; the rest are empty. */
    private function fakeFirst(string $class, $sequence, string $success): void
    {
        $empty = $class === PubMed::class ? ['esearchresult' => ['idlist' => []]] : $this->fixtureJson($success);
        Http::fake(['*' => $sequence->whenEmpty(Http::response($empty))]);
    }

    private function error(string $class): SourceError
    {
        try {
            $this->ask($class);
        } catch (SourceError $error) {
            return $error;
        }
        $this->fail('Expected a SourceError.');
    }

    #[DataProvider('sources')]
    public function test_a_429_with_retry_after_waits_that_long_and_tries_again(string $class, string $success): void
    {
        $this->fakeFirst($class, Http::sequence()->push('', 429, ['Retry-After' => '7']), $success);

        $this->assertSame([], $this->ask($class));

        Http::assertSentCount(2);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 7, 1);
    }

    #[DataProvider('sources')]
    public function test_a_429_without_retry_after_or_with_a_long_one_gives_up_for_this_run(string $class, string $success): void
    {
        Http::fake(['*' => Http::sequence()->pushStatus(429)->pushStatus(429, ['Retry-After' => '3600'])]);

        foreach ([1, 2] as $round) {
            $this->assertSame((new $class)->name().' asked us to wait; trying again on the next run.', $this->error($class)->getMessage());
        }
        Http::assertSentCount(2);
        Sleep::assertNeverSlept();
    }

    #[DataProvider('sources')]
    public function test_a_500_then_success_works(string $class, string $success): void
    {
        $this->fakeFirst($class, Http::sequence()->push('', 500), $success);

        $this->assertSame([], $this->ask($class));

        Http::assertSentCount(2);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 2, 1);
    }

    #[DataProvider('sources')]
    public function test_gives_up_after_two_retries(string $class, string $success): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->assertSame((new $class)->name().' answered with error 503.', $this->error($class)->getMessage());
        Http::assertSentCount(3);
    }

    #[DataProvider('sources')]
    public function test_three_429s_in_a_row_give_up_after_two_retries(string $class, string $success): void
    {
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '3'])]);

        $this->assertStringContainsString('asked us to wait', $this->error($class)->getMessage());
        Http::assertSentCount(3);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 3, 2);
    }

    #[DataProvider('sources')]
    public function test_a_retry_after_date_is_understood(string $class, string $success): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 03:00:00 UTC'));
        $this->fakeFirst($class, Http::sequence()->push('', 503, ['Retry-After' => 'Mon, 30 Nov 2026 03:00:09 GMT']), $success);

        $this->assertSame([], $this->ask($class));
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 9, 1);
    }

    #[DataProvider('sources')]
    public function test_a_5xx_uses_a_short_retry_after(string $class, string $success): void
    {
        $this->fakeFirst($class, Http::sequence()->push('', 502, ['Retry-After' => '4']), $success);
        $this->assertSame([], $this->ask($class));
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 4, 1);
    }

    #[DataProvider('sources')]
    public function test_a_5xx_with_a_long_retry_after_gives_up_at_once(string $class, string $success): void
    {
        Http::fake(['*' => Http::response('', 503, ['Retry-After' => '120'])]);
        $this->assertSame((new $class)->name().' answered with error 503.', $this->error($class)->getMessage());
        Sleep::assertNeverSlept();
    }

    #[DataProvider('sources')]
    public function test_a_timeout_gives_a_timeout_error_without_retry(string $class, string $success): void
    {
        Http::fake(['*' => fn ($request) => Create::rejectionFor(new NetworkTimeoutException('cURL error 28: Operation timed out for '.$request->url(), $request->toPsrRequest()))]);

        $this->assertSame((new $class)->name().' did not answer in time.', $this->error($class)->getMessage());
        Http::assertSentCount(1);
    }

    /** R1-95: no connection at all reads differently from a slow answer, and never holds the address. */
    #[DataProvider('sources')]
    public function test_no_connection_at_all_says_so_without_retry(string $class, string $success): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->assertSame((new $class)->name().' could not be reached from the server.', $this->error($class)->getMessage());
        Http::assertSentCount(1);
    }

    #[DataProvider('sources')]
    public function test_broken_json_gives_an_unreadable_error(string $class, string $success): void
    {
        Http::fake(['*' => Http::response($this->fixture('broken.json'))]);

        $this->assertSame((new $class)->name().' sent an answer that could not be read.', $this->error($class)->getMessage());
    }

    #[DataProvider('sources')]
    public function test_error_messages_contain_no_address_and_no_key(string $class, string $success): void
    {
        // One answer per round: busy, broken thrice, refused, unreadable, no connection.
        Http::fake(['*' => Http::sequence()->pushStatus(429)->pushStatus(503)->pushStatus(503)->pushStatus(503)
            ->pushStatus(403)->push('{"broken')->pushFailedConnection('cURL error 28 for https://example.test/?mailto=ern-test@example.test&api_key=test-key-123')]);

        $messages = [];
        foreach (range(1, 5) as $round) {
            $error = $this->error($class);
            $messages[] = $error->getMessage();

            foreach ([self::EMAIL, self::KEY, 'mailto', 'api_key', 'http', 'example.test'] as $secret) {
                $this->assertStringNotContainsString($secret, $error->getMessage());
            }
            $this->assertNull($error->getPrevious());
        }
        $this->assertCount(5, array_unique($messages), 'Each kind of failure was met once.');
    }

    #[DataProvider('sources')]
    public function test_an_invalid_contact_address_counts_as_missing(string $class, string $success): void
    {
        config(['services.sources.contact_email' => 'mailto:nobody']);
        Http::fake();

        $this->assertFalse((new $class)->isConfigured());
        $this->assertStringContainsString('was not asked', $this->error($class)->getMessage());
        Http::assertNothingSent();
    }

    public function test_stop_at_refuses_the_next_page_after_the_deadline(): void
    {
        $page = $this->fixtureJson('crossref-works-page1.json');
        $n = 0;
        Http::fake(['*' => function () use ($page, &$n) {
            $page['message']['next-cursor'] = 'N'.(++$n);
            $this->travel(2)->minutes();

            return Http::response($page);
        }]);

        $source = (new Crossref)->stopAt(CarbonImmutable::now()->addMinutes(3));
        try {
            $this->all($source->findSince(CarbonImmutable::parse('2026-11-01'), ['esports']));
            $this->fail('Expected a SourceError.');
        } catch (SourceError $error) {
            $this->assertSame('Crossref was stopped at the 5-minute limit; the search goes on in the next run.', $error->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_by_doi_ignores_the_deadline(): void
    {
        Http::fake(['api.crossref.org/*' => $this->fixtureJson('crossref-work.json')]);

        // No stop time is set for "Add by DOI", so a stop time of an earlier search run cannot reach it.
        $work = (new Crossref)->stopAt(CarbonImmutable::now()->subMinute())->stopAt(null)->byDoi('10.5555/example.2026.001');

        $this->assertNotNull($work);
        Http::assertSentCount(1);
    }

    public function test_a_wait_that_ends_after_the_deadline_is_not_slept(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 04:00:00'));
        Http::fake(['api.crossref.org/*' => Http::sequence()->push('', 503, ['Retry-After' => '30'])->push($this->fixtureJson('crossref-works-last.json'))]);

        try {
            $this->all((new Crossref)->stopAt(CarbonImmutable::now()->addSeconds(20))->findSince(CarbonImmutable::parse('2026-11-01'), ['esports']));
            $this->fail('Expected a SourceError.');
        } catch (SourceError $error) {
            $this->assertSame('Crossref was stopped at the 5-minute limit; the search goes on in the next run.', $error->getMessage());
        }
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }
}
