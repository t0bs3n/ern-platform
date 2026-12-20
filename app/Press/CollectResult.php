<?php

namespace App\Press;

/** How collecting one press source ended (R6-03): counts, or one fixed word. Used by the command and by "Collect now". */
final class CollectResult
{
    public const COLLECTED = 'collected';

    public const PROBLEM = 'problem';

    public const BUSY = 'busy';

    public const PAUSED = 'paused';

    public const GONE = 'gone';

    private function __construct(
        public readonly string $state,
        public readonly int $new = 0,
        public readonly int $known = 0,
        public readonly int $skipped = 0,
        public readonly ?string $problem = null,
    ) {}

    public static function collected(int $new, int $known, int $skipped): self
    {
        return new self(self::COLLECTED, $new, $known, $skipped);
    }

    public static function problem(string $word): self
    {
        return new self(self::PROBLEM, problem: $word);
    }

    public static function busy(): self
    {
        return new self(self::BUSY);
    }

    public static function paused(): self
    {
        return new self(self::PAUSED);
    }

    public static function gone(): self
    {
        return new self(self::GONE);
    }
}
