<?php

namespace App\Database\Sources;

use App\Models\Publication;

/** One work as a source describes it, in the form of a publication (R2-15). Stores nothing. */
final readonly class FoundWork
{
    public const ABSTRACT_MAX = 10000;

    public string $sourceId;

    public ?string $doi;

    public string $title;

    public string $authors;

    public string $venue;

    public ?string $url;

    public ?string $abstract;

    public ?string $language;

    public function __construct(
        public string $source,
        string $sourceId,
        ?string $doi,
        public string $type,
        string $title,
        string $authors,
        public int $year,
        string $venue,
        ?string $language,
        public bool $openAccess,
        ?string $url,
        ?string $abstract,
    ) {
        $this->doi = Publication::normalizeDoi($doi);
        // DATA_MODEL: source_id has 64 characters. A longer id (only very long DOIs) is hashed.
        $sourceId = self::clean($sourceId);
        $this->sourceId = mb_strlen($sourceId) > 64 ? 'sha1:'.sha1($sourceId) : $sourceId;
        $this->title = self::clean($title);
        $this->authors = self::clean($authors);
        $this->venue = mb_substr(self::clean($venue), 0, 500);
        $this->language = $language !== null && isset(Publication::LANGUAGES[$language]) ? $language : null;
        $url = trim((string) $url);
        $this->url = $this->doi === null && preg_match('#^https://[^\s<>"]+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        $abstract = self::clean((string) $abstract);
        $this->abstract = $abstract === '' ? null : mb_substr($abstract, 0, self::ABSTRACT_MAX);
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
