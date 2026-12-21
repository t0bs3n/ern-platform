<?php

namespace App\Database;

use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\Publication;
use App\Teaching\WithheldTalks;

/**
 * Reads and checks the table of the earlier database (R2-06). It writes nothing. Used by the trial run and by
 * the import alike, so both see the same rows.
 *
 * The file has a fixed place and name, so nothing can point elsewhere. It is strict: one bad row stops the
 * whole import and nothing is repaired. Everything this class reports is a row number and a fixed word: a cell,
 * a title, a name, a DOI or the text of a column name never appears in a message. The layout is written in
 * docs/DEPLOY.md ("Importing the old database").
 */
final class PublicationImportFile
{
    public const PATH = 'imports/publications.csv';

    public const SHOWN_PATH = 'shared/storage/app/private/imports/publications.csv';

    public const MAX_ROWS = 5000;

    public const MAX_BYTES = 10 * 1024 * 1024;

    public const ABSTRACT_MAX = 10000;

    /** The columns the file must have. */
    public const REQUIRED = ['title', 'authors', 'year', 'type', 'venue'];

    /** Every column the file may have. Any other column refuses the file. */
    public const COLUMNS = ['title', 'authors', 'year', 'type', 'venue', 'doi', 'url', 'language', 'topic', 'open_access', 'abstract'];

    private const HEADER_MESSAGE = 'The first row must name the columns title, authors, year, type and venue (docs/DEPLOY.md). Nothing was imported.';

    private const UNKNOWN_MESSAGE = 'The file has a column the import does not know (column %d). Remove it and try again. Nothing was imported.';

    private const THESIS_VENUE = '/^(?:Doctoral dissertation|Master[\'’]s thesis|Bachelor[\'’]s thesis), \S/u';

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1. `rows` are the rows to import,
     * `existing` the rows already in the database (skipped, not a problem), `twice` the rows that repeat an
     * earlier row of the file (skipped, not a problem).
     *
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, twice: list<int>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $parsed = self::csv()->read(fn (array $cells) => self::check($cells));
        $rows = $parsed['rows'];

        $have = self::existingKeys();
        $seen = ['doi' => [], 'title' => []];
        $existing = [];
        $twice = [];
        foreach ($rows as $number => $values) {
            $doi = $values['doi'];
            $title = self::titleKey($values);
            if (($doi !== null && isset($have['doi'][$doi])) || ($title !== null && isset($have['title'][$title]))) {
                $existing[] = $number;
                unset($rows[$number]);
            } elseif (($doi !== null && isset($seen['doi'][$doi])) || ($title !== null && isset($seen['title'][$title]))) {
                $twice[] = $number;
                unset($rows[$number]);
            } else {
                if ($doi !== null) {
                    $seen['doi'][$doi] = true;
                }
                if ($title !== null) {
                    $seen['title'][$title] = true;
                }
            }
        }

        return ['rows' => $rows, 'problems' => $parsed['problems'], 'existing' => $existing, 'twice' => $twice,
            'empty' => $parsed['empty'], 'records' => $parsed['records']];
    }

    /**
     * The DOIs (lower case) and the folded title and year of every entry of any status, as sets.
     * The same folding as the duplicate finder of the Database tab.
     *
     * @return array{doi: array<string, true>, title: array<string, true>}
     */
    public static function existingKeys(): array
    {
        $keys = ['doi' => [], 'title' => []];
        foreach (Publication::query()->select(['id', 'title', 'year', 'doi'])->lazyById(1000) as $row) {
            if ($row->doi !== null && $row->doi !== '') {
                $keys['doi'][mb_strtolower((string) $row->doi)] = true;
            }
            $title = self::titleKey(['title' => (string) $row->title, 'year' => (int) $row->year]);
            if ($title !== null) {
                $keys['title'][$title] = true;
            }
        }

        return $keys;
    }

    /**
     * The folded title and the year, or null when the title folds to nothing.
     *
     * @param  array<string, mixed>  $values
     */
    public static function titleKey(array $values): ?string
    {
        $fold = WithheldTalks::fold((string) $values['title']);

        return $fold === '' ? null : $fold.'|'.$values['year'];
    }

    public static function delete(): bool
    {
        return self::csv()->delete();
    }

    public static function exists(): bool
    {
        return self::csv()->exists();
    }

    private static function csv(): StrictCsv
    {
        return new StrictCsv(self::PATH, self::SHOWN_PATH, self::COLUMNS, self::REQUIRED, [], self::HEADER_MESSAGE,
            'the columns this import knows', 'Nothing was imported.',
            maxRows: self::MAX_ROWS, unknownMessage: self::UNKNOWN_MESSAGE, maxBytes: self::MAX_BYTES);
    }

    /**
     * @param  array<string, ?string>  $cells
     * @return array<string, mixed>|string the clean values, or the reason word
     */
    private static function check(array $cells): array|string
    {
        foreach ($cells as $cell) {
            if ($cell !== null && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $cell)) {
                return 'control character in a field';
            }
        }
        foreach ($cells as $name => $cell) {
            if ($cell !== null && $name !== 'abstract' && preg_match('/[\r\n\x{2028}\x{2029}\x{85}]/u', $cell) === 1) {
                return 'line break in '.$name;
            }
        }
        foreach ($cells as $name => $cell) {
            if ($cell !== null && preg_match('/<\/?[A-Za-z][A-Za-z0-9]*(?:\s[^<>]*)?\/?>|<!--|&lt;\/?[A-Za-z]/', $cell) === 1) {
                return 'HTML in '.$name;
            }
        }

        // Only runs of spaces are folded; the abstract keeps its line breaks. Nothing else is changed.
        foreach ($cells as $name => $cell) {
            if ($cell === null) {
                continue;
            }
            $cell = $name === 'abstract' ? str_replace(["\r\n", "\r"], "\n", $cell) : $cell;
            $cells[$name] = StrictCsv::cell(preg_replace('/[ \t]+/u', ' ', $cell) ?? $cell);
        }

        $title = $cells['title'] ?? null;
        if ($title === null) {
            return 'title missing';
        }
        if (mb_strlen($title) > 1000) {
            return 'title too long';
        }
        if (preg_match('/[\p{L}\p{N}]/u', $title) !== 1) {
            return 'title has no letters or digits';
        }

        $authors = $cells['authors'] ?? null;
        if ($authors === null) {
            return 'authors missing';
        }
        if (mb_strlen($authors) > 2000) {
            return 'authors too long';
        }
        if (ApaAuthors::problem($authors) !== null) {
            return 'authors not in APA form';
        }

        $last = (int) now()->year + 1;
        $year = $cells['year'] ?? null;
        if ($year === null || preg_match('/^\d{4}$/', $year) !== 1) {
            return 'year not four digits';
        }
        if ((int) $year < 1950 || (int) $year > $last) {
            return 'year before 1950 or after '.$last;
        }

        $type = $cells['type'] ?? null;
        if ($type === null) {
            return 'type missing';
        }
        $type = mb_strtolower($type);
        if (! array_key_exists($type, Publication::TYPES)) {
            return 'type not one of the seven';
        }

        $venue = $cells['venue'] ?? null;
        if ($venue === null) {
            return 'venue missing';
        }
        if (mb_strlen($venue) > 500) {
            return 'venue too long';
        }
        if ($type === 'thesis' && preg_match(self::THESIS_VENUE, $venue) !== 1) {
            return 'thesis venue not in the form Doctoral dissertation, Institution';
        }

        $doi = $cells['doi'] ?? null;
        if ($doi !== null) {
            if (preg_match('#^10\.\d{4,9}/\S+$#', $doi) !== 1) {
                return 'DOI not in the form 10.xxxx/...';
            }
            if (mb_strlen($doi) > 255) {
                return 'DOI too long';
            }
            $doi = mb_strtolower($doi);
        }

        $url = $cells['url'] ?? null;
        if ($url !== null) {
            if (preg_match('#^https://[^\s<>"]+$#i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return 'address not https';
            }
            if ($doi !== null) {
                return 'address and DOI both given';
            }
            if (mb_strlen($url) > 2048) {
                return 'address too long';
            }
        }

        $language = $cells['language'] ?? 'en';
        if (! array_key_exists($language, Publication::LANGUAGES)) {
            return 'language not a known two-letter code';
        }

        $topic = $cells['topic'] ?? null;
        if ($topic !== null && ! in_array($topic, Publication::TOPICS, true)) {
            return 'topic not one of the six';
        }

        $access = mb_strtolower((string) ($cells['open_access'] ?? ''));
        if (! in_array($access, ['', 'yes', 'no'], true)) {
            return 'open access not yes, no or empty';
        }

        $abstract = $cells['abstract'] ?? null;
        if ($abstract !== null && mb_strlen($abstract) > self::ABSTRACT_MAX) {
            return 'abstract too long';
        }

        return [
            'title' => $title,
            'authors' => $authors,
            'year' => (int) $year,
            'type' => $type,
            'venue' => $venue,
            'doi' => $doi,
            'url' => $url,
            'language' => $language,
            'topic' => $topic,
            'open_access' => $access === 'yes',
            'abstract' => $abstract,
        ];
    }
}
