<?php

namespace Tests\Feature\Press;

use App\Models\PressSource;
use App\Press\FeedFetcher;
use App\Press\PressCollector;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CollectsPress;
use Tests\TestCase;

/** R6-03: the safety chain in front of one request, and the request itself. Nothing here reaches the internet. */
class FeedFetcherTest extends TestCase
{
    use CollectsPress;
    use RefreshDatabase;

    private const HOST = 'press-a.example.org';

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

    private function collect(PressSource $source): array
    {
        $result = app(PressCollector::class)->collect($source->id);

        return [$result, $source->fresh()];
    }

    public function test_the_request_is_pinned_https_only_without_redirects_cookies_proxy_or_compression(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));
        $source->forceFill(['etag' => '"abc"', 'last_modified' => 'Tue, 19 Jan 2027 09:00:00 GMT'])->save();

        [$result] = $this->collect($source);

        $this->assertSame('collected', $result->state);
        $this->assertCount(1, $this->sentOptions);
        $o = $this->sentOptions[0];
        $this->assertSame([self::HOST.':443:'.self::PUBLIC_V4], $o['curl'][CURLOPT_RESOLVE]);
        $this->assertTrue($o['curl'][CURLOPT_FRESH_CONNECT]);
        $this->assertTrue($o['curl'][CURLOPT_FORBID_REUSE]);
        $this->assertSame(['https'], $o['protocols']);
        $this->assertFalse($o['allow_redirects']);
        $this->assertSame('', $o['proxy']);
        $this->assertFalse($o['cookies']);
        $this->assertFalse($o['decode_content']);
        $this->assertTrue($o['verify']);
        $this->assertSame(5, $o['connect_timeout']);
        $this->assertSame(15, $o['timeout']);
        $this->assertArrayNotHasKey('stream', $o);
        $this->assertIsCallable($o['progress']);
        $this->assertIsCallable($o['on_headers']);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://press-a.example.org/feed'
                && $request->header('User-Agent') === [FeedFetcher::USER_AGENT]
                && $request->header('Accept') === [FeedFetcher::ACCEPT]
                && $request->header('Accept-Encoding') === ['identity']
                && $request->header('If-None-Match') === ['"abc"']
                && $request->header('If-Modified-Since') === ['Tue, 19 Jan 2027 09:00:00 GMT'];
        });
    }

    public function test_an_ipv6_address_is_pinned_in_brackets_and_all_checked_addresses_are_listed(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->resolver->set(self::HOST, [self::PUBLIC_V4, self::PUBLIC_V6]);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        $this->collect($source);

        $this->assertSame([self::HOST.':443:'.self::PUBLIC_V4.',['.self::PUBLIC_V6.']'], $this->sentOptions[0]['curl'][CURLOPT_RESOLVE]);
    }

    public function test_resolver_is_asked_once_and_the_first_answer_is_pinned(): void
    {
        $source = $this->sourceOn(self::HOST);
        // A name that gives a public address the first time and 127.0.0.1 the next (DNS rebinding).
        $this->resolver->queue(self::HOST, [self::PUBLIC_V4], ['127.0.0.1']);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        [$result] = $this->collect($source);

        $this->assertSame('collected', $result->state);
        $this->assertSame([self::HOST], $this->resolver->calls);
        $this->assertSame([self::HOST.':443:'.self::PUBLIC_V4], $this->sentOptions[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($this->sentOptions[0]['curl']));
    }

    /** @return array<string, array{list<string>}> */
    public static function privateAnswers(): array
    {
        return [
            'loopback' => [['127.0.0.1']],
            'private' => [['10.0.0.5']],
            'metadata' => [['169.254.169.254']],
            'ipv6 loopback' => [['::1']],
            'unique local' => [['fd00::1']],
            'ipv4 as ipv6' => [['::ffff:127.0.0.1']],
            'one public and one private' => [[self::PUBLIC_V4, '10.0.0.5']],
            'one private and one public' => [['127.0.0.1', self::PUBLIC_V4]],
            'a public ipv6 and a loopback' => [[self::PUBLIC_V6, '::1']],
            'not an address at all' => [['not-an-address']],
        ];
    }

    /** @param list<string> $answer */
    #[DataProvider('privateAnswers')]
    public function test_private_answers_are_refused_before_any_request(array $answer): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->resolver->set(self::HOST, $answer);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('problem', $result->state);
        $this->assertSame('address-refused', $result->problem);
        $this->assertSame('address-refused', $fresh->last_problem);
        $this->assertSame(1, $fresh->failures);
        Http::assertNothingSent();
        $this->assertSame(0, $source->items()->count());
    }

    public function test_a_name_that_passes_the_letter_check_but_resolves_privately_is_stopped(): void
    {
        // R6-02's hand-over: these names look fine as letters.
        foreach (['127.0.0.1.nip.io' => '127.0.0.1', 'localhost.localdomain' => '127.0.0.1', 'kubernetes.default.svc' => '10.96.0.1', 'printer.corp' => '192.168.1.20'] as $host => $address) {
            $source = $this->sourceOn($host);
            $this->resolver->set($host, [$address]);

            [$result] = $this->collect($source);

            $this->assertSame('address-refused', $result->problem, $host);
        }
        Http::assertNothingSent();
    }

    public function test_no_answer_is_address_refused(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->resolver->set(self::HOST, []);

        [$result] = $this->collect($source);

        $this->assertSame('address-refused', $result->problem);
        Http::assertNothingSent();
    }

    public function test_a_301_is_moved_and_no_second_request_is_sent(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, '', 301, ['Location' => 'https://127.0.0.1/internal']);

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('moved', $result->problem);
        $this->assertSame('moved', $fresh->last_problem);
        Http::assertSentCount(1);
    }

    public function test_a_500_is_answer_500(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, 'oops', 500);

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('answer-500', $result->problem);
        $this->assertSame('The feed answered with an error (500).', $fresh->problemSentence());
        Http::assertSentCount(1);
    }

    public function test_a_timeout_is_timeout(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->answers[self::HOST] = Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received');

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('timeout', $result->problem);
        $this->assertSame('timeout', $fresh->last_problem);

        // A failure without curl's number is also a timeout; any other curl error is `failed` (the text is never kept).
        $this->answers[self::HOST] = Http::failedConnection('Connection reset');
        $this->assertSame('timeout', $this->collect($source)[0]->problem);
        $this->answers[self::HOST] = Http::failedConnection('cURL error 7: Failed to connect to press-a.example.org port 443');
        [$result, $fresh] = $this->collect($source);
        $this->assertSame('failed', $result->problem);
        $this->assertSame('failed', $fresh->last_problem);
        $this->assertSame('The last collection did not work.', $fresh->problemSentence());
    }

    public function test_3_mb_body_is_too_large(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, str_repeat('a', 3 * 1024 * 1024));

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('too-large', $result->problem);
        // One byte over the limit is too large as well.
        $this->feedAnswers(self::HOST, str_repeat('a', FeedFetcher::MAX_BYTES + 1));
        $this->assertSame('too-large', $this->collect($source)[0]->problem);
        $this->assertSame('The feed is larger than 2 MB.', $fresh->problemSentence());
        $this->assertSame(0, $source->items()->count());
    }

    public function test_exactly_2_mb_is_still_read(): void
    {
        $source = $this->sourceOn(self::HOST);
        $body = $this->fixture('rss.xml', self::HOST);
        $body = str_replace('</channel>', '<!--'.str_repeat('x', FeedFetcher::MAX_BYTES - strlen($body) - 7).'--></channel>', $body);
        $this->assertSame(FeedFetcher::MAX_BYTES, strlen($body));
        $this->feedAnswers(self::HOST, $body);

        [$result] = $this->collect($source);

        $this->assertSame('collected', $result->state);
    }

    public function test_content_length_above_2_mb_is_too_large(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, 'short body', 200, ['Content-Type' => 'application/rss+xml', 'Content-Length' => (string) (FeedFetcher::MAX_BYTES + 1)]);

        [$result] = $this->collect($source);

        $this->assertSame('too-large', $result->problem);
    }

    public function test_the_size_guards_abort_above_the_limit(): void
    {
        $tooLarge = false;
        $options = (new FeedFetcher)->options(self::HOST, [self::PUBLIC_V4], $tooLarge);

        // The progress callback: false (go on) up to the limit, true (stop the transfer) above it.
        $this->assertFalse($options['progress'](0, FeedFetcher::MAX_BYTES, 0, 0));
        $this->assertFalse($tooLarge);
        $this->assertTrue($options['progress'](0, FeedFetcher::MAX_BYTES + 1, 0, 0));
        $this->assertTrue($tooLarge);

        // The header callback: a Content-Length above the limit stops before any body is read.
        $tooLarge = false;
        $options = (new FeedFetcher)->options(self::HOST, [self::PUBLIC_V4], $tooLarge);
        $options['on_headers'](new Response(200, ['Content-Length' => (string) FeedFetcher::MAX_BYTES]));
        $this->assertFalse($tooLarge);
        try {
            $options['on_headers'](new Response(200, ['Content-Length' => (string) (FeedFetcher::MAX_BYTES + 1)]));
            $this->fail('The header guard did not stop the transfer.');
        } catch (\RuntimeException) {
            $this->assertTrue($tooLarge);
        }
    }

    public function test_gzip_encoding_and_html_content_type_are_not_a_feed(): void
    {
        $source = $this->sourceOn(self::HOST);
        $body = $this->fixture('rss.xml', self::HOST);

        $this->feedAnswers(self::HOST, $body, 200, ['Content-Type' => 'application/rss+xml', 'Content-Encoding' => 'gzip']);
        $this->assertSame('not-a-feed', $this->collect($source)[0]->problem);

        $this->feedAnswers(self::HOST, $body, 200, ['Content-Type' => 'text/html; charset=utf-8']);
        $this->assertSame('not-a-feed', $this->collect($source)[0]->problem);

        // A usual media type with a parameter, and no media type at all, are fine.
        $this->feedAnswers(self::HOST, $body, 200, ['Content-Type' => 'Application/RSS+XML; charset=UTF-8']);
        $this->assertSame('collected', $this->collect($source)[0]->state);
        $this->feedAnswers(self::HOST, $body, 200, ['Content-Encoding' => 'identity']);
        $this->assertSame('collected', $this->collect($source)[0]->state);
    }

    public function test_304_is_success_and_sends_the_stored_validators(): void
    {
        $source = $this->sourceOn(self::HOST);
        $source->forceFill(['etag' => '"v1"', 'last_modified' => 'Tue, 19 Jan 2027 09:00:00 GMT', 'last_problem' => 'timeout', 'failures' => 2])->save();
        $this->feedAnswers(self::HOST, '', 304);

        [$result, $fresh] = $this->collect($source);

        $this->assertSame('collected', $result->state);
        $this->assertSame(0, $result->new);
        $this->assertNull($fresh->last_problem);
        $this->assertSame(0, $fresh->failures);
        $this->assertNotNull($fresh->last_success_at);
        $this->assertSame('"v1"', $fresh->etag);
        Http::assertSent(fn (Request $r) => $r->header('If-None-Match') === ['"v1"']);
    }

    public function test_only_printable_validators_are_stored_and_sent(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST), 200, ['Content-Type' => 'application/rss+xml', 'ETag' => '"fine-1"', 'Last-Modified' => 'Tue, 19 Jan 2027 09:00:00 GMT']);
        $this->assertSame('collected', $this->collect($source)[0]->state);
        $fresh = $source->fresh();
        $this->assertSame('"fine-1"', $fresh->etag);
        $this->assertSame('Tue, 19 Jan 2027 09:00:00 GMT', $fresh->last_modified);

        // An over-long validator is not kept.
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST), 200, ['Content-Type' => 'application/rss+xml', 'ETag' => str_repeat('a', 300), 'Last-Modified' => str_repeat('b', 70)]);
        $this->collect($source);
        $fresh = $source->fresh();
        $this->assertNull($fresh->etag);
        $this->assertNull($fresh->last_modified);
    }

    public function test_the_real_curl_handler_accepts_the_options_and_connects_only_to_the_pinned_address(): void
    {
        // The one test that uses curl itself. The name ends in .invalid, so it can never be looked up; it is pinned to 127.0.0.1,
        // so nothing leaves this machine. "Could not connect" (7) and never "could not resolve" (6) proves that Guzzle accepts the
        // options and that the name is not asked for.
        Http::allowStrayRequests(['https://press-pin.invalid/*']);
        $fetcher = new FeedFetcher;

        $result = $fetcher->fetch('https://press-pin.invalid/feed', ['127.0.0.1'], null, null);

        $this->assertFalse($result->ok);
        $this->assertNotSame(6, $fetcher->lastErrno, 'The name was looked up: the pin does not work.');
        // Nothing listens on port 443 of this machine (7); if something does, curl gets as far as the certificate check.
        $this->assertContains($fetcher->lastErrno, [7, 35, 51, 58, 60, 28, 56], 'errno '.var_export($fetcher->lastErrno, true));
    }

    public function test_the_pinned_request_never_uses_the_environment_proxy(): void
    {
        // The environment is read from $_SERVER first (PHP copies it there at start), so all three places are set.
        $old = [getenv('HTTPS_PROXY'), getenv('https_proxy'), $_SERVER['HTTPS_PROXY'] ?? null, $_SERVER['https_proxy'] ?? null, $_ENV['HTTPS_PROXY'] ?? null, $_ENV['https_proxy'] ?? null];
        foreach (['HTTPS_PROXY', 'https_proxy'] as $name) {
            putenv($name.'=http://proxy.invalid:9');
            $_SERVER[$name] = $_ENV[$name] = 'http://proxy.invalid:9';
        }
        try {
            Http::allowStrayRequests(['https://press-pin.invalid/*']);
            $fetcher = new FeedFetcher;
            $fetcher->fetch('https://press-pin.invalid/feed', ['127.0.0.1'], null, null);

            // Through the proxy the name proxy.invalid would be looked up (curl error 5, "could not resolve proxy"); direct, it is the
            // connection to the pinned 127.0.0.1:443.
            $this->assertNotSame(5, $fetcher->lastErrno, 'The environment proxy was used.');
            $this->assertNotSame(6, $fetcher->lastErrno);
            // Not through any proxy at all (56: a proxy refused the tunnel). Direct, nothing listens on 127.0.0.1:443.
            $this->assertContains($fetcher->lastErrno, [7, 35, 51, 58, 60, 28], 'errno '.var_export($fetcher->lastErrno, true));
        } finally {
            foreach (['HTTPS_PROXY' => [$old[0], $old[2], $old[4]], 'https_proxy' => [$old[1], $old[3], $old[5]]] as $name => [$env, $server, $envVar]) {
                putenv($env === false ? $name : $name.'='.$env);
                if ($server === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $server;
                }
                if ($envVar === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $envVar;
                }
            }
        }
    }
}
