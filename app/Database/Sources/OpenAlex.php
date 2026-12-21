<?php

namespace App\Database\Sources;

use App\Models\Publication;
use Carbon\CarbonImmutable;
use Generator;

/**
 * OpenAlex (R2-15). Since February 2026 OpenAlex no longer uses a contact address; a free key
 * raises the daily budget tenfold and goes along when it is set. The filter "added since" is
 * for paying customers only, so works are asked by publication date (from_publication_date).
 */
class OpenAlex extends Source
{
    public const WORKS = 'https://api.openalex.org/works';

    public const TYPES = ['article' => 'article', 'review' => 'article', 'book' => 'book', 'book-chapter' => 'chapter', 'report' => 'report'];

    private const SELECT = 'id,doi,display_name,type,publication_year,language,open_access,primary_location,authorships,abstract_inverted_index,biblio';

    public function name(): string
    {
        return 'OpenAlex';
    }

    protected function paceMs(): int
    {
        return 110;
    }

    /** OpenAlex no longer uses a contact address, so none is sent. */
    public function userAgent(): string
    {
        return 'ERN-Platform/1.0 (https://esportsresearch.net)';
    }

    /** @return Generator<int, FoundWork> */
    public function findSince(CarbonImmutable $from, array $terms): Generator
    {
        $this->ensureConfigured();
        $terms = $this->cleanTerms($terms);
        if ($terms === []) {
            return;
        }

        $query = [
            'filter' => 'from_publication_date:'.$from->format('Y-m-d'),
            'search' => implode(' OR ', array_map(fn ($term) => str_contains($term, ' ') ? '"'.$term.'"' : $term, $terms)),
            'per-page' => self::PAGE_SIZE,
            'select' => self::SELECT,
        ];
        $key = config('services.sources.openalex_key');
        if (is_string($key) && trim($key) !== '') {
            $query['api_key'] = trim($key);
        }

        $cursor = '*';
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->json($this->get(self::WORKS, $query + ['cursor' => $cursor]));
            $results = $data['results'] ?? null;
            if (! is_array($results)) {
                throw SourceError::unreadable($this->name());
            }
            foreach ($results as $item) {
                if (is_array($item) && ($work = $this->map($item))) {
                    yield $work;
                }
            }

            $next = $data['meta']['next_cursor'] ?? null;
            if ($results === [] || ! is_string($next) || $next === '' || $next === $cursor) {
                return;
            }
            $cursor = $next;
        }
    }

    /**
     * The title and the abstract of one DOI, for loading abstracts (R2-27): one work, asked by its DOI. The
     * answer holds only the id, the title and the abstract. A free key goes along when it is set. Null when the
     * DOI is malformed (nothing is asked) or OpenAlex does not know it. The address and the fields follow the
     * single-work request of OpenAlex's documentation as remembered; they were not checked again (R2-27 brief).
     *
     * @throws SourceError
     */
    public function abstractByDoi(string $doi): ?DoiAbstract
    {
        $this->ensureConfigured();
        $doi = Publication::normalizeDoi($doi);
        if ($doi === null || ! preg_match('#^10\.\d{4,9}/\S+$#', $doi)) {
            return null;
        }

        $query = ['select' => 'id,display_name,abstract_inverted_index'];
        $key = config('services.sources.openalex_key');
        if (is_string($key) && trim($key) !== '') {
            $query['api_key'] = trim($key);
        }

        $path = implode('/', array_map('rawurlencode', explode('/', $doi)));
        $response = $this->get(self::WORKS.'/doi:'.$path, $query, retry: true, timeout: 30, pace: true, acceptStatus: [404]);
        if ($response->status() === 404) {
            return null;
        }
        $item = $this->json($response);
        $index = $item['abstract_inverted_index'] ?? null;

        return new DoiAbstract(
            AbstractText::fromJats(self::str($item['display_name'] ?? null)) ?? '',
            AbstractText::fromInvertedIndex(is_array($index) ? $index : null),
        );
    }

    /** @param  array<mixed>  $item */
    private function map(array $item): ?FoundWork
    {
        $location = is_array($item['primary_location'] ?? null) ? $item['primary_location'] : [];
        $venueSource = is_array($location['source'] ?? null) ? $location['source'] : [];

        $type = self::TYPES[self::str($item['type'] ?? null)] ?? null;
        if ($type === 'article' && self::str($venueSource['type'] ?? null) === 'conference') {
            $type = 'proceedings';
        }

        $people = [];
        foreach (is_array($item['authorships'] ?? null) ? $item['authorships'] : [] as $authorship) {
            $name = self::str(is_array($authorship) ? ($authorship['author']['display_name'] ?? null) : null);
            if ($name !== '') {
                $people[] = AuthorLine::splitDisplayName($name);
            }
        }
        $authors = AuthorLine::format($people);
        $title = AbstractText::fromJats(self::str($item['display_name'] ?? null)) ?? '';
        $year = (int) ($item['publication_year'] ?? 0);
        $id = (string) preg_replace('#^https://openalex\.org/#', '', self::str($item['id'] ?? null));

        if ($type === null || $id === '' || $title === '' || $year < 1900 || $authors === '') {
            return null;
        }

        $language = self::str($item['language'] ?? null);
        $index = $item['abstract_inverted_index'] ?? null;

        return new FoundWork(
            source: 'openalex',
            sourceId: $id,
            doi: self::str($item['doi'] ?? null) ?: null,
            type: $type,
            title: $title,
            authors: $authors,
            year: $year,
            venue: $this->venue($type, $venueSource, is_array($item['biblio'] ?? null) ? $item['biblio'] : []),
            language: preg_match('/^[a-z]{2}$/', $language) ? $language : null,
            openAccess: ($item['open_access']['is_oa'] ?? false) === true,
            url: self::str($location['landing_page_url'] ?? null) ?: null,
            abstract: AbstractText::fromInvertedIndex(is_array($index) ? $index : null),
        );
    }

    /**
     * @param  array<mixed>  $source
     * @param  array<mixed>  $biblio
     */
    private function venue(string $type, array $source, array $biblio): string
    {
        $name = self::str($source['display_name'] ?? null);
        if ($type === 'book' || $type === 'report') {
            return self::str($source['host_organization_name'] ?? null) ?: $name;
        }
        if ($type !== 'article') {
            return $name;
        }

        $volume = self::str($biblio['volume'] ?? null);
        $issue = self::str($biblio['issue'] ?? null);
        $first = self::str($biblio['first_page'] ?? null);
        $last = self::str($biblio['last_page'] ?? null);
        $parts = [$name];
        if ($volume !== '') {
            $parts[] = $volume.($issue !== '' ? '('.$issue.')' : '');
        }
        $parts[] = $first !== '' && $last !== '' && $last !== $first ? $first.'-'.$last : $first;

        return implode(', ', array_filter($parts, fn ($part) => $part !== ''));
    }
}
