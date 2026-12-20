<?php

namespace App\Press;

/** What one request to a press feed brought (R6-03). A problem is one fixed word; an outside text is never kept. */
final class FetchResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly bool $notModified,
        public readonly ?string $body,
        public readonly ?string $etag,
        public readonly ?string $lastModified,
        public readonly ?string $problem,
        /** The class of the exception behind `failed` (for the log line); never its message. */
        public readonly ?string $exception = null,
    ) {}

    public static function body(string $body, ?string $etag, ?string $lastModified): self
    {
        return new self(true, false, $body, $etag, $lastModified, null);
    }

    public static function notModified(): self
    {
        return new self(true, true, null, null, null, null);
    }

    public static function problem(string $word, ?string $exception = null): self
    {
        return new self(false, false, null, null, null, $word, $exception);
    }
}
