<?php

namespace App\Database\Sources;

use App\Models\Publication;

/** One work as a source describes it, in the form of a publication (R2-15). Stores nothing. */
final readonly class FoundWork
{
    public const ABSTRACT_MAX = 10000;

    // The size of the columns in publications and publication_candidates (a TEXT column holds 65535 bytes).
    public const DOI_MAX = 255;

    public const URL_MAX = 2048;

    public const TITLE_MAX = 5000;

    public const AUTHORS_MAX = 10000;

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
        // A value that cannot be stored (the columns of publication_candidates) is dropped, never cut:
        // one odd record must not stop a whole source.
        $doi = Publication::normalizeDoi($doi);
        $this->doi = $doi !== null && mb_strlen($doi) > self::DOI_MAX ? null : $doi;
        // DATA_MODEL: source_id has 64 characters. A longer id (only very long DOIs) is hashed.
        $sourceId = self::clean($sourceId);
        $this->sourceId = mb_strlen($sourceId) > 64 ? 'sha1:'.sha1($sourceId) : $sourceId;
        $this->title = mb_substr(self::clean($title), 0, self::TITLE_MAX);
        $this->authors = mb_substr(self::clean($authors), 0, self::AUTHORS_MAX);
        $this->venue = mb_substr(self::clean($venue), 0, 500);
        $this->language = $language !== null && isset(Publication::LANGUAGES[$language]) ? $language : null;
        $url = trim((string) $url);
        $this->url = $this->doi === null && mb_strlen($url) <= self::URL_MAX && preg_match('#^https://[^\s<>"]+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        $abstract = self::clean((string) $abstract);
        $this->abstract = $abstract === '' ? null : mb_substr($abstract, 0, self::ABSTRACT_MAX);
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
