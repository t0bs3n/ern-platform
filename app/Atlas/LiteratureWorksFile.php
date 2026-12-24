<?php

namespace App\Atlas;

use App\Database\ApaAuthors;
use App\Database\PublicationCells;
use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\Publication;

/**
 * Reads and checks one part of the works of the literature database (R9-09). It writes nothing. Everything it reports is
 * a row number and a fixed word, never a cell. The layout is written in docs/DEPLOY.md.
 */
final class LiteratureWorksFile
{
    public const PATH = 'imports/literature-works.csv';

    public const COLUMNS = ['literature_id', 'title', 'authors', 'year', 'type', 'venue', 'doi', 'url', 'language', 'open_access', 'keywords',
        'topics', 'themes', 'method', 'countries', 'people', 'citations', 'citations_on', 'review'];

    /**
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $seen = ['literature_id' => [], 'doi' => []];

        return self::csv()->read(function (array $cells) use (&$seen): array|string {
            $row = self::check($cells);
            if (is_string($row)) {
                return $row;
            }
            foreach (['literature_id' => 'literature id twice in the file', 'doi' => 'DOI twice in the file'] as $column => $word) {
                if ($row[$column] === null) {
                    continue;
                }
                if (isset($seen[$column][$row[$column]])) {
                    return $word;
                }
                $seen[$column][$row[$column]] = true;
            }

            return $row;
        });
    }

    public static function csv(): StrictCsv
    {
        return new StrictCsv(self::PATH, 'shared/storage/app/private/'.self::PATH, self::COLUMNS, self::COLUMNS, [],
            'The first row must name the 19 columns of the works file (docs/DEPLOY.md). Nothing was imported.',
            'the columns this import knows', 'Nothing was imported.',
            unknownMessage: 'The file has a column the import does not know (column %d). Remove it and try again. Nothing was imported.', maxBytes: LiteraturePeopleFile::MAX_BYTES);
    }

    /**
     * @param  array<string, ?string>  $cells
     * @return array<string, mixed>|string
     */
    private static function check(array $cells): array|string
    {
        $cells = PublicationCells::clean($cells);
        if (is_string($cells)) {
            return $cells;
        }
        if ($cells['literature_id'] === null) {
            return 'literature id missing';
        }
        if (preg_match(LiteraturePeopleFile::ID, $cells['literature_id']) !== 1) {
            return 'literature id not in the form';
        }
        $work = PublicationCells::work($cells, venueRequired: false, languageRequired: true, thesisWithoutDegree: true);
        if (is_string($work)) {
            return $work;
        }
        $access = PublicationCells::openAccess($cells['open_access']);
        if (is_string($access)) {
            return $access;
        }
        [$keywords, $problem] = PublicationCells::keywords($cells['keywords']);
        if ($problem !== null) {
            return $problem;
        }

        $atlas = self::atlas($cells);
        if (is_string($atlas)) {
            return $atlas;
        }

        $citations = $cells['citations'];
        $day = $cells['citations_on'];
        if ($citations !== null && preg_match('/\A\d{1,7}\z/', $citations) !== 1) {
            return 'citations not a whole number';
        }
        if ($citations !== null && $day === null) {
            return 'citations without a day';
        }
        if ($citations === null && $day !== null) {
            return 'day without citations';
        }
        if ($day !== null) {
            if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return 'day of the citations not YYYY-MM-DD';
            }
            if ($day > now()->addDay()->toDateString()) {
                return 'day of the citations in the future';
            }
        }
        if (! in_array($cells['review'], [Publication::REVIEWED, Publication::OPEN, Publication::UNCLEAR], true)) {
            return 'review not reviewed, open or unclear';
        }

        return ['literature_id' => $cells['literature_id'], 'venue' => (string) $work['venue']] + $work + $atlas + [
            'open_access' => $access,
            'keywords' => $keywords,
            'citations' => $citations === null ? null : (int) $citations,
            'citations_on' => $day,
            'review' => $cells['review'],
        ];
    }

    /**
     * Topics, themes, countries, method and people of a row. The abstracts file (R9-10) has the same columns.
     *
     * @param  array<string, ?string>  $cells
     * @return array{topics: list<string>, themes: list<string>, countries: list<string>, method: ?string, people: list<string>}|string
     */
    public static function atlas(array $cells): array|string
    {
        $lists = [];
        foreach (self::lists() as $column => [$allowed, $max, $unknown, $tooMany]) {
            $lists[$column] = self::split($cells[$column]);
            if (array_diff($lists[$column], $allowed) !== []) {
                return $unknown;
            }
            if (count($lists[$column]) > $max) {
                return $tooMany;
            }
        }
        if ($cells['method'] !== null && ! Methods::exists($cells['method'])) {
            return 'method not one of the seven';
        }
        $people = self::split($cells['people']);
        foreach ($people as $person) {
            if (preg_match(LiteraturePeopleFile::ID, $person) !== 1) {
                return 'person id not in the form';
            }
        }
        if (count($people) > ApaAuthors::MAX_AUTHORS) {
            return 'more than '.ApaAuthors::MAX_AUTHORS.' people';
        }

        return $lists + ['method' => $cells['method'], 'people' => $people];
    }

    /** @return array<string, array{list<string>, int, string, string}> */
    private static function lists(): array
    {
        return [
            'topics' => [Topics::keys(), Topics::MAX_PER_WORK, 'topic not one of the 20', 'more than '.Topics::MAX_PER_WORK.' topics'],
            'themes' => [Topics::themeKeys(), Topics::MAX_THEMES_PER_WORK, 'theme not in the list', 'more than '.Topics::MAX_THEMES_PER_WORK.' themes'],
            'countries' => [Countries::codes(), Countries::MAX_PER_WORK, 'country not in the list', 'more than '.Countries::MAX_PER_WORK.' countries'],
        ];
    }

    /** @return list<string> the parts between the semicolons, without empty ones and repeats */
    private static function split(?string $cell): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(';', (string) $cell)), fn (string $part) => $part !== '')));
    }
}
