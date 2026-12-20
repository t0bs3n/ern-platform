<?php

namespace App\Press;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * One request to one press feed (R6-03). The collector has already checked the address and every address the name resolved to
 * (FeedAddress, HostResolver, PublicAddress); this class pins the request to exactly those addresses and sends it:
 *  - https only, no redirect (a 3xx is `moved`; the Location header is never read), no cookie, no proxy (a proxy would look the name up itself);
 *  - `CURLOPT_RESOLVE` makes curl connect to the checked addresses and never ask DNS again (a name switched after the check changes nothing);
 *  - never `stream`: Guzzle sends a streaming request to PHP streams, which ignore every curl option and would look the name up again;
 *  - `Accept-Encoding: identity` and no decoding, so 2 MB on the wire is 2 MB in memory (no compression bomb); the transfer is stopped
 *    above 2 MB by the progress callback, and a `Content-Length` above 2 MB stops before the body is read;
 *  - one attempt, no retry.
 * Whatever happens, the answer is a FetchResult with a body or one fixed word. An outside error text is never kept.
 */
class FeedFetcher
{
    public const MAX_BYTES = 2097152;

    public const USER_AGENT = 'ERN-Platform/1.0 (+https://esportsresearch.net)';

    public const ACCEPT = 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.9';

    private const MEDIA_TYPES = ['application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml'];

    /** The curl error number of the last failed request (a number, never a text). Only tests read it. */
    public ?int $lastErrno = null;

    /** @param list<string> $addresses the checked addresses of the host, pinned for this one request */
    public function fetch(string $url, array $addresses, ?string $etag, ?string $lastModified): FetchResult
    {
        $this->lastErrno = null;
        // Without curl the client would fall back to PHP streams and resolve the name again, so nothing is sent.
        if (! function_exists('curl_init') || $addresses === []) {
            return FetchResult::problem('failed');
        }

        $tooLarge = false;
        $options = $this->options(FeedAddress::host($url), $addresses, $tooLarge);
        $headers = ['Accept' => self::ACCEPT, 'User-Agent' => self::USER_AGENT, 'Accept-Encoding' => 'identity'];
        if ($etag !== null && $etag !== '' && $this->printable($etag)) {
            $headers['If-None-Match'] = $etag;
        }
        if ($lastModified !== null && $lastModified !== '' && $this->printable($lastModified)) {
            $headers['If-Modified-Since'] = $lastModified;
        }

        try {
            $response = Http::withOptions($options)->withHeaders($headers)->get($url);
        } catch (Throwable $e) {
            // The flag is read first: an aborted transfer is a failure of curl, but the cause is the size.
            if ($tooLarge) {
                return FetchResult::problem('too-large');
            }

            $word = $this->wordFor($e);

            return FetchResult::problem($word, $word === 'failed' ? $e::class : null);
        }

        $length = $response->header('Content-Length');
        if ($tooLarge || ($length !== '' && ctype_digit($length) && (int) $length > self::MAX_BYTES) || strlen($response->body()) > self::MAX_BYTES) {
            return FetchResult::problem('too-large');
        }

        $status = $response->status();
        if ($status === 304) {
            return FetchResult::notModified();
        }
        if ($status >= 300 && $status <= 399) {
            return FetchResult::problem('moved');
        }
        if ($status !== 200) {
            return FetchResult::problem('answer-'.$status);
        }

        $encoding = strtolower(trim($response->header('Content-Encoding')));
        if ($encoding !== '' && $encoding !== 'identity') {
            return FetchResult::problem('not-a-feed');
        }
        $type = $response->header('Content-Type');
        if ($type !== '' && ! in_array(strtolower(trim(explode(';', $type)[0])), self::MEDIA_TYPES, true)) {
            return FetchResult::problem('not-a-feed');
        }

        $newEtag = $response->header('ETag');
        $newModified = $response->header('Last-Modified');

        return FetchResult::body(
            $response->body(),
            $newEtag !== '' && strlen($newEtag) <= 255 && $this->printable($newEtag) ? $newEtag : null,
            $newModified !== '' && strlen($newModified) <= 64 && $this->printable($newModified) ? $newModified : null,
        );
    }

    /**
     * The request options (public so that a test can read them). `$tooLarge` is set by the two size guards.
     *
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    public function options(string $host, array $addresses, bool &$tooLarge): array
    {
        $pinned = array_map(static fn (string $a) => str_contains($a, ':') ? '['.$a.']' : $a, $addresses);

        return [
            'connect_timeout' => 5,
            'timeout' => 15,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'proxy' => '',
            'cookies' => false,
            // Certificates are checked (Guzzle's default), said here so that nobody switches it off.
            'verify' => true,
            'decode_content' => false,
            'http_errors' => false,
            'curl' => [
                CURLOPT_RESOLVE => [$host.':443:'.implode(',', $pinned)],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ],
            'on_headers' => function ($response) use (&$tooLarge): void {
                $length = $response->getHeaderLine('Content-Length');
                if ($length !== '' && ctype_digit($length) && (int) $length > self::MAX_BYTES) {
                    $tooLarge = true;
                    throw new RuntimeException('too large');
                }
            },
            'progress' => function ($downloadTotal, $downloaded) use (&$tooLarge): bool {
                if ($downloaded > self::MAX_BYTES) {
                    $tooLarge = true;

                    return true;
                }

                return false;
            },
        ];
    }

    private function wordFor(Throwable $e): string
    {
        // Only the curl error number is read from the exception. The text itself holds the address and is never kept.
        $errno = null;
        for ($current = $e; $current !== null && $errno === null; $current = $current->getPrevious()) {
            if (preg_match('/^cURL error (\d+)/', $current->getMessage(), $match) === 1) {
                $errno = (int) $match[1];
            }
        }
        $this->lastErrno = $errno;

        // 28: the time ran out. No number at all (a connection that failed without curl's own report): also a timeout.
        if ($e instanceof ConnectionException && ($errno === null || $errno === 28)) {
            return 'timeout';
        }

        return 'failed';
    }

    private function printable(string $value): bool
    {
        return preg_match('/^[\x20-\x7e]+$/D', $value) === 1;
    }
}
