<?php

namespace App\Database;

use App\Atlas\Topics;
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
    public const COLUMNS = ['title', 'authors', 'year', 'type', 'venue', 'doi', 'url', 'language', 'topic', 'open_access', 'abstract', 'keywords'];

    private const HEADER_MESSAGE = 'The first row must name the columns title, authors, year, type and venue (docs/DEPLOY.md). Nothing was imported.';

    private const UNKNOWN_MESSAGE = 'The file has a column the import does not know (column %d). Remove it and try again. Nothing was imported.';

    private const THESIS_VENUE = '/^(?:Doctoral dissertation|Master[\'’]s thesis|Bachelor[\'’]s thesis), \S/u';

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1. `rows` are the rows to import.
     * Rows that match an entry already in the database are sorted (R2-27): `complete` fills an empty abstract or
     * empty keywords of that entry (the values to fill, by row), `existing` has nothing to fill or points to a
     * merged entry (skipped, not a problem), `ambiguous` matches more than one entry by title and year (skipped),
     * `other_doi` has the title and year of an entry or an earlier row but another DOI, so it is another work
     * (skipped, for a check by hand), `twice` repeats an earlier row of the file (skipped, not a problem).
     *
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, complete: array<int, array{id: int, abstract: ?string, keywords: ?string}>, existing: list<int>, ambiguous: list<int>, other_doi: list<int>, twice: list<int>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $parsed = self::csv()->read(fn (array $cells) => self::check($cells));
        $rows = $parsed['rows'];

        $have = self::existingKeys();
        $seen = ['doi' => [], 'title' => []];
        $claimed = [];
        $complete = [];
        $existing = [];
        $ambiguous = [];
        $otherDoi = [];
        $twice = [];
        foreach ($rows as $number => $values) {
            $match = self::match($values, $have);
            if ($match === 'ambiguous') {
                $ambiguous[] = $number;
                unset($rows[$number]);
            } elseif ($match !== null) {
                unset($rows[$number]);
                $info = $have['entries'][$match];
                // Two different DOIs are two different works, also when title and year agree ("Introduction").
                $otherWork = $values['doi'] !== null && $info['doi'] !== null && $values['doi'] !== $info['doi'];
                if ($otherWork) {
                    $otherDoi[] = $number;
                } elseif ($info['status'] === Publication::MERGED) {
                    $existing[] = $number;
                } elseif (isset($claimed[$match])) {
                    $twice[] = $number;
                } else {
                    $claimed[$match] = true;
                    $fill = self::fill($values, $info);
                    if ($fill['abstract'] !== null || $fill['keywords'] !== null) {
                        $complete[$number] = ['id' => $match] + $fill;
                    } else {
                        $existing[] = $number;
                    }
                }
            } elseif ($values['doi'] !== null && isset($seen['doi'][$values['doi']])) {
                $twice[] = $number;
                unset($rows[$number]);
            } elseif (($title = self::titleKey($values)) !== null && isset($seen['title'][$title])) {
                $first = $seen['title'][$title];
                if ($values['doi'] !== null && $first !== '' && $first !== $values['doi']) {
                    $otherDoi[] = $number;
                } else {
                    $twice[] = $number;
                }
                unset($rows[$number]);
            } else {
                if ($values['doi'] !== null) {
                    $seen['doi'][$values['doi']] = true;
                }
                $title = self::titleKey($values);
                if ($title !== null) {
                    $seen['title'][$title] = (string) $values['doi'];
                }
            }
        }

        return ['rows' => $rows, 'problems' => $parsed['problems'], 'complete' => $complete, 'existing' => $existing,
            'ambiguous' => $ambiguous, 'other_doi' => $otherDoi, 'twice' => $twice, 'empty' => $parsed['empty'], 'records' => $parsed['records']];
    }

    /**
     * The entry a row of the file stands for: the id, 'ambiguous' when the title and year fit more than one entry,
     * or null when there is none. The DOI wins: when it points to one entry and the title to another, the DOI's
     * entry is the one.
     *
     * @param  array<string, mixed>  $values
     * @param  array{doi: array<string, int>, title: array<string, list<int>>, entries: array<int, array{status: string, doi: ?string, abstract: bool, keywords: bool}>}  $have
     */
    public static function match(array $values, array $have): int|string|null
    {
        if ($values['doi'] !== null && isset($have['doi'][$values['doi']])) {
            return $have['doi'][$values['doi']];
        }
        $title = self::titleKey($values);
        $ids = $title === null ? [] : ($have['title'][$title] ?? []);

        return count($ids) > 1 ? 'ambiguous' : ($ids[0] ?? null);
    }

    /**
     * What the row may put into an entry: only what is empty there, only what the row has.
     *
     * @param  array<string, mixed>  $values
     * @param  array{status: string, doi: ?string, abstract: bool, keywords: bool}  $info
     * @return array{abstract: ?string, keywords: ?string}
     */
    public static function fill(array $values, array $info): array
    {
        return [
            'abstract' => $info['abstract'] ? null : $values['abstract'],
            'keywords' => $info['keywords'] ? null : $values['keywords'],
        ];
    }

    /**
     * The DOIs (lower case) and the folded title and year of every entry of any status, with the ids, and what
     * each entry has already. The same folding as the duplicate finder of the Database tab, except for Chinese, Japanese and Korean titles.
     *
     * @return array{doi: array<string, int>, title: array<string, list<int>>, entries: array<int, array{status: string, doi: ?string, abstract: bool, keywords: bool}>}
     */
    public static function existingKeys(): array
    {
        $keys = ['doi' => [], 'title' => [], 'entries' => []];
        $rows = Publication::query()
            ->selectRaw("id, title, year, doi, status, (abstract IS NOT NULL OR abstract_source = 'editor') AS has_abstract, (keywords IS NOT NULL) AS has_keywords")
            ->lazyById(1000);
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $doi = $row->doi !== null && $row->doi !== '' ? mb_strtolower((string) $row->doi) : null;
            $keys['entries'][$id] = ['status' => (string) $row->status, 'doi' => $doi, 'abstract' => (bool) $row->has_abstract, 'keywords' => (bool) $row->has_keywords];
            if ($doi !== null) {
                $keys['doi'][$doi] = $id;
            }
            $title = self::titleKey(['title' => (string) $row->title, 'year' => (int) $row->year]);
            if ($title !== null) {
                $keys['title'][$title][] = $id;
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
        $title = (string) $values['title'];
        // Two different titles in Chinese would fold to the same rest, so those are compared as they are.
        $fold = self::losesLetters($title)
            ? mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)))
            : WithheldTalks::fold($title);

        return $fold === '' ? null : $fold.'|'.$values['year'];
    }

    /** Whether the title has letters of a script that folding drops (Chinese, Japanese, Korean). */
    public static function losesLetters(string $title): bool
    {
        return preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $title) === 1;
    }

    public static function delete(): bool
    {
        return self::csv()->delete();
    }

    public static function exists(): bool
    {
        return self::csv()->exists();
    }

    public static function leftBehind(): string
    {
        return self::csv()->leftBehind();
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
            return 'type not one of the ten';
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
        if ($topic !== null && ! in_array($topic, Topics::keys(), true)) {
            return 'topic not one of the 20';
        }

        $access = mb_strtolower((string) ($cells['open_access'] ?? ''));
        if (! in_array($access, ['', 'yes', 'no'], true)) {
            return 'open access not yes, no or empty';
        }

        $abstract = $cells['abstract'] ?? null;
        if ($abstract !== null && mb_strlen($abstract) > self::ABSTRACT_MAX) {
            return 'abstract too long';
        }

        $keywords = null;
        if (($cells['keywords'] ?? null) !== null) {
            [$keywords, $problem] = Keywords::parse($cells['keywords']);
            if ($problem !== null) {
                return Keywords::IMPORT_WORDS[$problem];
            }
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
            'keywords' => $keywords,
        ];
    }
}
