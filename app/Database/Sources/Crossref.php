<?php

namespace App\Database\Sources;

use App\Models\Publication;
use Carbon\CarbonImmutable;
use Generator;

/**
 * Crossref's public REST API (R2-15). The contact address goes along as mailto and in the
 * User-Agent ("polite pool"). Since July 2026 list requests are limited to 3 a second in that
 * pool and 1 a second without it, so list requests are sent at most one a second.
 */
class Crossref extends Source
{
    public const WORKS = 'https://api.crossref.org/works';

    /** Crossref's types and what they are in the database. Other types are skipped. */
    public const TYPES = [
        'journal-article' => 'article',
        'book' => 'book', 'monograph' => 'book', 'edited-book' => 'book', 'reference-book' => 'book',
        'book-chapter' => 'chapter', 'book-section' => 'chapter', 'book-part' => 'chapter',
        'proceedings-article' => 'proceedings',
        'report' => 'report', 'report-component' => 'report',
    ];

    /** Only fields Crossref lists as selectable: an unknown one would make every request fail. */
    private const SELECT = 'DOI,type,title,subtitle,author,issued,container-title,volume,issue,page,article-number,publisher,license,abstract';

    public function name(): string
    {
        return 'Crossref';
    }

    protected function paceMs(): int
    {
        return 1000;
    }

    /** @return Generator<int, FoundWork> */
    public function findSince(CarbonImmutable $from, array $terms): Generator
    {
        $this->ensureConfigured();
        $terms = $this->cleanTerms($terms);
        if ($terms === []) {
            return;
        }

        $filter = 'from-created-date:'.$from->format('Y-m-d');
        foreach (array_keys(self::TYPES) as $type) {
            $filter .= ',type:'.$type;
        }

        $cursor = '*';
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->json($this->get(self::WORKS, [
                'filter' => $filter,
                'query.bibliographic' => implode(' ', $terms),
                'rows' => self::PAGE_SIZE,
                'cursor' => $cursor,
                'select' => self::SELECT,
                'mailto' => $this->contact(),
            ]));
            $items = $data['message']['items'] ?? null;
            if (! is_array($items)) {
                throw SourceError::unreadable($this->name());
            }
            foreach ($items as $item) {
                if (is_array($item) && ($work = $this->map($item))) {
                    yield $work;
                }
            }

            $next = $data['message']['next-cursor'] ?? null;
            if ($items === [] || ! is_string($next) || $next === '') {
                return;
            }
            $cursor = $next;
        }
    }

    /**
     * The details of one DOI, for "Add a publication by DOI" (R2-19). It runs while a person
     * waits, so it is asked once, briefly, without retries. Null when Crossref does not know it.
     *
     * @throws SourceError
     */
    public function byDoi(string $doi): ?FoundWork
    {
        $this->ensureConfigured();
        $doi = Publication::normalizeDoi($doi);
        if ($doi === null || ! preg_match('#^10\.\d{4,9}/\S+$#', $doi)) {
            return null;
        }

        $path = implode('/', array_map('rawurlencode', explode('/', $doi)));
        $response = $this->get(self::WORKS.'/'.$path, ['mailto' => $this->contact()], retry: false, timeout: 10, pace: false, acceptStatus: [404]);
        if ($response->status() === 404) {
            return null;
        }
        $item = $this->json($response)['message'] ?? null;

        return is_array($item) ? $this->map($item) : throw SourceError::unreadable($this->name());
    }

    /**
     * The title and the abstract of one DOI, for loading abstracts (R2-27). Unlike byDoi it takes any type of
     * work, retries when Crossref is busy and keeps the pause between requests, because it runs in a long job
     * and no person waits. Null when the DOI is malformed (nothing is asked) or Crossref does not know it.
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

        $path = implode('/', array_map('rawurlencode', explode('/', $doi)));
        $response = $this->get(self::WORKS.'/'.$path, ['mailto' => $this->contact()], retry: true, timeout: 30, pace: true, acceptStatus: [301, 308, 404]);
        // A DOI that was replaced by another one leads on to that one. It is not followed (see followsRedirects), and the other
        // source is asked instead: as an error the entry would be asked again on every run (seen on staging, R1-95).
        if (in_array($response->status(), [301, 308], true) && ! self::leadsToAnotherDoi($response->header('Location'), $doi)) {
            throw SourceError::refused($this->name(), $response->status());
        }
        if (in_array($response->status(), [301, 308, 404], true)) {
            return null;
        }
        $item = $this->json($response)['message'] ?? null;
        if (! is_array($item)) {
            throw SourceError::unreadable($this->name());
        }

        $title = AbstractText::fromJats(self::first($item['title'] ?? null)) ?? '';
        $subtitle = AbstractText::fromJats(self::first($item['subtitle'] ?? null));
        if ($title !== '' && $subtitle !== null && ! str_contains(mb_strtolower($title), mb_strtolower($subtitle))) {
            $title .= ': '.$subtitle;
        }

        return new DoiAbstract($title, AbstractText::abstractFromJats(self::str($item['abstract'] ?? null)));
    }

    /** @param  array<mixed>  $item */
    private function map(array $item): ?FoundWork
    {
        $type = self::TYPES[self::str($item['type'] ?? null)] ?? null;
        $doi = self::str($item['DOI'] ?? null);

        $title = AbstractText::fromJats(self::first($item['title'] ?? null)) ?? '';
        $subtitle = AbstractText::fromJats(self::first($item['subtitle'] ?? null));
        if ($title !== '' && $subtitle !== null && ! str_contains(mb_strtolower($title), mb_strtolower($subtitle))) {
            $title .= ': '.$subtitle;
        }

        $year = (int) ($item['issued']['date-parts'][0][0] ?? 0);

        $people = [];
        foreach (is_array($item['author'] ?? null) ? $item['author'] : [] as $author) {
            if (! is_array($author)) {
                continue;
            }
            $family = self::str($author['family'] ?? null);
            $people[] = $family !== '' ? [$family, self::str($author['given'] ?? null)] : [self::str($author['name'] ?? null), null];
        }
        $authors = AuthorLine::format($people);

        if ($type === null || $doi === '' || $title === '' || $year < 1900 || $authors === '') {
            return null;
        }

        $openAccess = false;
        foreach (is_array($item['license'] ?? null) ? $item['license'] : [] as $license) {
            $openAccess = $openAccess || str_contains(self::str(is_array($license) ? ($license['URL'] ?? null) : null), 'creativecommons.org');
        }
        $language = self::str($item['language'] ?? null);

        return new FoundWork(
            source: 'crossref',
            sourceId: $doi,
            doi: $doi,
            type: $type,
            title: $title,
            authors: $authors,
            year: $year,
            venue: $this->venue($type, $item),
            language: preg_match('/^[a-z]{2}$/', $language) ? $language : null,
            openAccess: $openAccess,
            url: null,
            abstract: AbstractText::abstractFromJats(self::str($item['abstract'] ?? null)),
        );
    }

    /** @param  array<mixed>  $item */
    private function venue(string $type, array $item): string
    {
        $container = self::first($item['container-title'] ?? null);
        $publisher = self::str($item['publisher'] ?? null);

        if ($type === 'article') {
            $volume = self::str($item['volume'] ?? null);
            $issue = self::str($item['issue'] ?? null);
            $where = self::str($item['article-number'] ?? null) ?: self::str($item['page'] ?? null);
            $parts = [$container];
            if ($volume !== '') {
                $parts[] = $volume.($issue !== '' ? '('.$issue.')' : '');
            }
            $parts[] = $where;

            return implode(', ', array_filter($parts, fn ($part) => $part !== ''));
        }

        return in_array($type, ['book', 'report'], true) ? ($publisher ?: $container) : ($container ?: $publisher);
    }

    /** Crossref sends lists ("title": ["…"]); a plain string is taken as it is, never letter by letter. */
    private static function first(mixed $value): string
    {
        return self::str(is_array($value) ? ($value[0] ?? null) : $value);
    }

    /** A DOI that was replaced, not an address of the register that moved: then the same DOI stands in the new address. */
    private static function leadsToAnotherDoi(string $location, string $doi): bool
    {
        $location = mb_strtolower(rawurldecode($location));

        return preg_match('#/10\.\d{4,9}/\S#', $location) === 1 && ! str_contains($location, mb_strtolower($doi));
    }

    /** The register answers itself (R1-51): the contact address in the question goes to no other host. */
    protected function followsRedirects(): bool
    {
        return false;
    }
}
