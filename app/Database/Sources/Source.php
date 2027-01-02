<?php

namespace App\Database\Sources;

use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * What the three public sources share (R2-15): the contact address, one request after the other
 * with a pause between them, two retries when a source is busy, and errors that never show an
 * address or a key. All waiting goes through the framework's Sleep, so tests do not wait.
 */
abstract class Source
{
    /** At most this many result pages per source and run. */
    public const MAX_PAGES = 5;

    public const PAGE_SIZE = 100;

    /** A source that asks for a longer wait than this is tried again on the next run. */
    public const MAX_WAIT_SECONDS = 60;

    /** The waits before the first and the second retry when the source names none. */
    private const RETRY_SECONDS = [2, 5];

    private int $requests = 0;

    /** The time after which no further request is sent (the nightly search, R2-16). Null: no limit. */
    private ?CarbonImmutable $deadline = null;

    /** The source's name in messages: "Crossref". */
    abstract public function name(): string;

    /** The pause before every request after the first, in milliseconds. */
    abstract protected function paceMs(): int;

    /**
     * New works since a day that match one of the terms. Nothing is asked when no term is given.
     *
     * @param  list<string>  $terms
     * @return iterable<FoundWork>
     *
     * @throws SourceError
     */
    abstract public function findSince(CarbonImmutable $from, array $terms): iterable;

    /** No request is sent at or after this time (checked before every attempt). Null removes the limit. */
    public function stopAt(?CarbonImmutable $deadline): static
    {
        $this->deadline = $deadline;

        return $this;
    }

    public function isConfigured(): bool
    {
        return filter_var($this->contact(), FILTER_VALIDATE_EMAIL) !== false;
    }

    protected function contact(): string
    {
        $email = config('services.sources.contact_email');

        return is_string($email) ? trim($email) : '';
    }

    public function userAgent(): string
    {
        return 'ERN-Platform/1.0 (https://esportsresearch.net; mailto:'.$this->contact().')';
    }

    /** @throws SourceError */
    protected function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw SourceError::notConfigured($this->name());
        }
    }

    /**
     * Terms as plain words for a query: characters with a meaning in a query language are dropped.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    protected function cleanTerms(array $terms): array
    {
        $clean = [];
        foreach ($terms as $term) {
            $term = trim((string) preg_replace(['/["\[\]|,()*:]/u', '/\s+/u'], ['', ' '], (string) $term));
            if ($term !== '') {
                $clean[] = $term;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * One GET request. A 429 with a short Retry-After and a 5xx are tried twice more.
     *
     * @param  array<string, scalar>  $query
     * @param  list<int>  $acceptStatus  answers the caller handles itself, such as 404
     *
     * @throws SourceError
     */
    protected function get(string $url, array $query, bool $retry = true, int $timeout = 30, bool $pace = true, array $acceptStatus = []): Response
    {
        $tries = $retry ? count(self::RETRY_SECONDS) + 1 : 1;

        for ($attempt = 1; ; $attempt++) {
            if ($this->deadline !== null && CarbonImmutable::now()->greaterThanOrEqualTo($this->deadline)) {
                throw SourceError::outOfTime($this->name());
            }
            if ($pace && $this->requests > 0) {
                Sleep::for($this->paceMs())->milliseconds();
            }
            $this->requests++;

            try {
                $response = Http::connectTimeout(10)->timeout($timeout)->withUserAgent($this->userAgent())
                    ->withOptions($this->followsRedirects() ? [] : ['allow_redirects' => false])->get($url, $query);
            } catch (ConnectionException|TransferException $e) {
                // Only the kind of the error is looked at: its message holds the address asked.
                $cause = $e instanceof ConnectionException ? $e->getPrevious() : $e;

                throw $cause instanceof ConnectException ? SourceError::unreachable($this->name()) : SourceError::timeout($this->name());
            }

            $status = $response->status();
            if ($response->successful() || in_array($status, $acceptStatus, true)) {
                return $response;
            }

            $wait = $this->retryAfter($response);
            if ($status === 429) {
                if ($attempt >= $tries || $wait === null || $wait > self::MAX_WAIT_SECONDS) {
                    throw SourceError::rateLimited($this->name());
                }
            } elseif ($status >= 500) {
                $wait ??= self::RETRY_SECONDS[$attempt - 1] ?? null;
                if ($attempt >= $tries || $wait === null || $wait > self::MAX_WAIT_SECONDS) {
                    throw SourceError::refused($this->name(), $status);
                }
            } else {
                throw SourceError::refused($this->name(), $status);
            }

            // Waiting past the stop time would only delay the stop: give up now.
            if ($this->deadline !== null && CarbonImmutable::now()->addSeconds($wait)->greaterThanOrEqualTo($this->deadline)) {
                throw SourceError::outOfTime($this->name());
            }
            Sleep::for($wait)->seconds();
        }
    }

    /** Whether an answer may lead to another address. Without it a redirect is a refusal. */
    protected function followsRedirects(): bool
    {
        return true;
    }

    /** Retry-After in seconds, as a number or an HTTP date; null when missing or unreadable. */
    private function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $time = strtotime($value);

        return $time === false ? null : max(0, $time - Carbon::now()->getTimestamp());
    }

    /**
     * @return array<mixed>
     *
     * @throws SourceError
     */
    protected function json(Response $response): array
    {
        $data = json_decode($response->body(), true);
        if (! is_array($data)) {
            throw SourceError::unreadable($this->name());
        }

        return $data;
    }

    /** A value from nested arrays that must be a string; anything else is ''. */
    protected static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }
}
