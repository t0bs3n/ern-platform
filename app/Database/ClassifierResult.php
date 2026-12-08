<?php

namespace App\Database;

/**
 * What one article check came to (R2-18). `error` is always one of the fixed texts of the
 * Classifier, never text from the answer, an exception or the key.
 */
final readonly class ClassifierResult
{
    public function __construct(
        public bool $ok,
        public ?bool $esports = null,
        public ?string $topic = null,
        public ?string $reason = null,
        public bool $stopRun = false,
        public bool $countsAsAttempt = false,
        public ?string $error = null,
    ) {}

    public static function valid(bool $esports, ?string $topic, ?string $reason): self
    {
        return new self(true, $esports, $topic, $reason, countsAsAttempt: true);
    }

    public static function failed(?string $error, bool $stopRun, bool $countsAsAttempt): self
    {
        return new self(false, error: $error, stopRun: $stopRun, countsAsAttempt: $countsAsAttempt);
    }
}
