<?php

namespace App\Backup;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The off-site storage (R1-34): one folder on a WebDAV server (Koofr), reached with the framework's HTTP client.
 * It puts, lists and deletes inside that one folder and nowhere else. The address, user and password are never
 * written out: every failure leaves here as an OffsiteStorageException with a fixed word and a status number.
 */
class OffsiteStorage
{
    /** The pause before the one retry of an upload. */
    public const RETRY_SECONDS = 30;

    /** The most one put() may take from its start, retry included: the scheduler's run of 600 seconds has to cover it. */
    public const DEADLINE_SECONDS = 540;

    private const LISTING_MAX_BYTES = 1048576;

    private const PROPFIND = '<?xml version="1.0" encoding="utf-8"?><propfind xmlns="DAV:"><prop><resourcetype/><getcontentlength/></prop></propfind>';

    private function __construct(private readonly string $folderUrl, private readonly string $user, private readonly string $password) {}

    /**
     * Null when the address is not one we may use: it must be https, with a host, and no name, password, query or fragment.
     */
    public static function from(string $url, string $user, string $password): ?self
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || str_contains($url, '?') || str_contains($url, '#') || str_contains($url, '@')) {
            return null;
        }

        return new self(rtrim(trim($url), '/'), $user, $password);
    }

    /** The decoded path of the configured folder, without a closing slash. */
    public function folderPath(): string
    {
        return rtrim(rawurldecode((string) parse_url($this->folderUrl, PHP_URL_PATH)), '/');
    }

    /**
     * Puts the file into the folder under $name. One retry after 30 seconds on a connection error, a 5xx or a 429,
     * but only when the retry can still end within 540 seconds of the start (elapsed + 30 + the upload's own limit);
     * otherwise the first failure is thrown, so that it is recorded.
     *
     * @throws OffsiteStorageException
     */
    public function put(string $name, string $path): void
    {
        $url = $this->fileUrl($name);
        $started = Carbon::now()->getTimestamp();
        for ($attempt = 1; ; $attempt++) {
            $retry = false;
            try {
                $handle = fopen($path, 'rb');
                if ($handle === false) {
                    throw new OffsiteStorageException('answer');
                }
                $response = $this->client(self::uploadSeconds($path))->withBody(Utils::streamFor($handle), 'application/octet-stream')->send('PUT', $url);
                if ($response->successful()) {
                    return;
                }
                $retry = $response->serverError() || $response->status() === 429;
                $failure = $this->refused($response);
            } catch (ConnectionException $e) {
                $retry = true;
                $failure = new OffsiteStorageException('network', null, $e::class);
            }
            $elapsed = Carbon::now()->getTimestamp() - $started;
            if (! $retry || $attempt >= 2 || $elapsed + self::RETRY_SECONDS + self::uploadSeconds($path) > self::DEADLINE_SECONDS) {
                throw $failure;
            }
            Sleep::for(self::RETRY_SECONDS)->seconds();
        }
    }

    /**
     * What the folder holds, one level deep.
     *
     * @return list<array{name: string, parent: string, collection: bool, size: ?int}>
     *
     * @throws OffsiteStorageException
     */
    public function listing(): array
    {
        try {
            $response = $this->client()->timeout(30)->withHeaders(['Depth' => '1'])->withBody(self::PROPFIND, 'application/xml')->send('PROPFIND', $this->folderUrl.'/');
        } catch (ConnectionException $e) {
            throw new OffsiteStorageException('network', null, $e::class);
        }
        if ($response->status() !== 207) {
            throw $this->refused($response);
        }
        $body = $response->body();
        if (strlen($body) > self::LISTING_MAX_BYTES) {
            throw new OffsiteStorageException('answer', 207);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            throw new OffsiteStorageException('answer', 207);
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $entries = [];
        foreach ($xml->xpath('//d:response') ?: [] as $response) {
            $response->registerXPathNamespace('d', 'DAV:');
            $href = (string) ($response->xpath('d:href')[0] ?? '');
            $path = rawurldecode((string) parse_url($href, PHP_URL_PATH));
            // A path with an empty or a dot segment (for example an encoded "%2F" or "%2e%2e") is never one of ours.
            $odd = str_contains($path, '//') || array_intersect(['.', '..'], explode('/', $path)) !== [];
            $size = $response->xpath('.//d:prop/d:getcontentlength')[0] ?? null;
            $entries[] = [
                'name' => basename($path),
                'parent' => $odd ? '' : rtrim(dirname($path), '/'),
                'collection' => $response->xpath('.//d:prop/d:resourcetype/d:collection') !== [] || str_ends_with($path, '/'),
                'size' => $size !== null && ctype_digit(trim((string) $size)) ? (int) trim((string) $size) : null,
            ];
        }

        return $entries;
    }

    /**
     * Deletes one file of the folder. The name is one the caller matched itself, never a name taken from the server.
     *
     * @throws OffsiteStorageException
     */
    public function delete(string $name): void
    {
        try {
            $response = $this->client()->timeout(30)->send('DELETE', $this->fileUrl($name));
        } catch (ConnectionException $e) {
            throw new OffsiteStorageException('network', null, $e::class);
        }
        // A file that is already gone is what we wanted.
        if (! $response->successful() && $response->status() !== 404) {
            throw $this->refused($response);
        }
    }

    private function fileUrl(string $name): string
    {
        return $this->folderUrl.'/'.rawurlencode($name);
    }

    /** Redirects are not followed: a redirect could lead the password to another host. TLS verification stays on. */
    private function client(int $timeout = 150): PendingRequest
    {
        return Http::withBasicAuth($this->user, $this->password)->withoutRedirecting()->connectTimeout(15)->timeout($timeout);
    }

    /** 150 seconds plus one per megabyte, at most 480. put() adds a retry only inside its 540-second deadline. */
    public static function uploadSeconds(string $path): int
    {
        $megabytes = (int) ceil((int) @filesize($path) / 1048576);

        return min(480, 150 + $megabytes);
    }

    private function refused(Response $response): OffsiteStorageException
    {
        $status = $response->status();
        $word = match (true) {
            in_array($status, [401, 403], true) => 'sign-in',
            in_array($status, [404, 409], true) => 'folder',
            $status === 507 => 'full',
            default => 'answer',
        };

        return new OffsiteStorageException($word, $status);
    }
}
