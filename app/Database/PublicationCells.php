<?php

namespace App\Database;

use App\Members\StrictCsv;
use App\Models\Publication;

/**
 * The checks of a publication's cells, shared by the import of the earlier database (R2-06) and the import of the
 * literature database (R9-09). A problem is a fixed word and never holds the cell. The values come back as they are
 * stored: a bulk insert does not pass the model.
 */
final class PublicationCells
{
    private const THESIS_VENUE = '/^(?:Doctoral dissertation|Master[\'’]s thesis|Bachelor[\'’]s thesis), \S/u';

    private const THESIS_VENUE_WITHOUT_DEGREE = '/^(?:Doctoral dissertation|Master[\'’]s thesis|Bachelor[\'’]s thesis|Thesis), \S/u';

    /**
     * @param  array<string, ?string>  $cells
     * @param  list<string>  $multiline  columns that may hold line breaks
     * @return array<string, ?string>|string the cells with single spaces, or the reason word
     */
    public static function clean(array $cells, array $multiline = []): array|string
    {
        foreach ($cells as $cell) {
            if ($cell !== null && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $cell)) {
                return 'control character in a field';
            }
        }
        foreach ($cells as $name => $cell) {
            if ($cell !== null && ! in_array($name, $multiline, true) && preg_match('/[\r\n\x{2028}\x{2029}\x{85}]/u', $cell) === 1) {
                return 'line break in '.$name;
            }
        }
        foreach ($cells as $name => $cell) {
            if ($cell !== null && preg_match('/<\/?[A-Za-z][A-Za-z0-9]*(?:\s[^<>]*)?\/?>|<!--|&lt;\/?[A-Za-z]/', $cell) === 1) {
                return 'HTML in '.$name;
            }
        }

        // Only runs of spaces are folded; a column with several lines keeps its breaks. Nothing else is changed.
        foreach ($cells as $name => $cell) {
            if ($cell === null) {
                continue;
            }
            $cell = in_array($name, $multiline, true) ? str_replace(["\r\n", "\r"], "\n", $cell) : $cell;
            $cells[$name] = StrictCsv::cell(preg_replace('/[ \t]+/u', ' ', $cell) ?? $cell);
        }

        return $cells;
    }

    /**
     * Title, authors, year, type, venue, DOI, address and language.
     *
     * @param  array<string, ?string>  $cells
     * @return array{title: string, authors: string, year: int, type: string, venue: ?string, doi: ?string, url: ?string, language: string}|string
     */
    public static function work(array $cells, bool $venueRequired = true, bool $languageRequired = false, bool $thesisWithoutDegree = false): array|string
    {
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
        if ($venue === null && $venueRequired) {
            return 'venue missing';
        }
        if (mb_strlen((string) $venue) > 500) {
            return 'venue too long';
        }
        if ($type === 'thesis' && $venue !== null && preg_match($thesisWithoutDegree ? self::THESIS_VENUE_WITHOUT_DEGREE : self::THESIS_VENUE, $venue) !== 1) {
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

        $language = $cells['language'] ?? ($languageRequired ? null : 'en');
        if ($language === null) {
            return 'language missing';
        }
        if (! array_key_exists($language, Publication::LANGUAGES)) {
            return 'language not a known two-letter code';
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
        ];
    }

    /** Whether it is open access, or the reason word. */
    public static function openAccess(?string $cell): bool|string
    {
        $access = mb_strtolower((string) $cell);

        return in_array($access, ['', 'yes', 'no'], true) ? $access === 'yes' : 'open access not yes, no or empty';
    }

    /** @return array{0: ?string, 1: ?string} the value to store and the reason word */
    public static function keywords(?string $cell): array
    {
        if ($cell === null) {
            return [null, null];
        }
        [$keywords, $problem] = Keywords::parse($cell);

        return $problem === null ? [$keywords, null] : [null, Keywords::IMPORT_WORDS[$problem]];
    }
}
