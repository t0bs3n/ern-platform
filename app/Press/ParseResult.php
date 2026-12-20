<?php

namespace App\Press;

/** What the parser made of a feed body (R6-03): the usable items and a count of those it skipped per reason, or one fixed problem word. */
final class ParseResult
{
    /**
     * @param  list<FeedItem>  $items
     * @param  array<string, int>  $skipped  reason (`untitled`, `link`, `old`) => count
     */
    public function __construct(
        public readonly array $items,
        public readonly array $skipped,
        public readonly ?string $problem,
    ) {}

    public static function problem(string $word): self
    {
        return new self([], [], $word);
    }

    public function skippedCount(): int
    {
        return array_sum($this->skipped);
    }
}
