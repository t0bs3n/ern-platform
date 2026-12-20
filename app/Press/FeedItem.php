<?php

namespace App\Press;

use Carbon\CarbonImmutable;

/**
 * The five values the platform keeps of a feed item (R6-03): title, link, date, first category, and the hash of the item's id
 * (the id text itself is never kept). Nothing else of the feed ever reaches this object.
 */
final class FeedItem
{
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly CarbonImmutable $publishedAt,
        public readonly ?string $category,
        public readonly string $guidHash,
        public readonly string $urlHash,
    ) {}
}
