<?php

namespace App\Conference;

use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSlot;
use App\Teaching\WithheldTalks;

/**
 * Reads and checks the abstract file of one conference (R4-08). It writes nothing. Used by the trial run and by
 * the import alike, so both see the same rows.
 *
 * The file has a fixed place and name, so nothing can point elsewhere. It is strict: one bad row stops the
 * whole import. Everything this class reports is a row number and a fixed word: a cell, a title, a name or the
 * text of a column name never appears in a message. The layout is written in docs/DEPLOY.md.
 */
final class AbstractImportFile
{
    public const PATH = 'imports/abstracts.csv';

    public const SHOWN_PATH = 'shared/storage/app/private/imports/abstracts.csv';

    public const MAX_ROWS = 500;

    /** The columns the file must have. The one place to change when the layout changes. */
    public const REQUIRED = ['id', 'status', 'title', 'format', 'authors_byline', 'abstract'];

    /** Every column the file may have (the export's own names, brackets and hyphens read as spaces). */
    public const COLUMNS = [
        'id', 'conference', 'status', 'title', 'format', 'authors_byline', 'abstract', 'keywords', 'references', 'page', 'session_details',
    ];

    private const HEADER_MESSAGE = 'The first row must name the columns ID, Status, Title, Format, Authors (byline) and Abstract (docs/DEPLOY.md). Nothing was imported.';

    private const UNKNOWN_MESSAGE = 'The file has a column the import does not know (column %d). Remove it and try again.';

    /** The words of the file and the stored ones. The export (R5-15) reads it backwards. */
    public const FORMATS = ['talk' => 'talk', 'online talk' => 'online', 'poster' => 'poster', 'panel' => 'panel', 'workshop' => 'workshop'];

    /** Note: author names not found. Not a problem. */
    public const NOTE_NAMES = 'author names not found, add them in the editor';

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1. `rows` are the rows to import,
     * `existing` the rows whose ID is on the platform already (skipped, not a problem). Each row holds the
     * fields of the abstract plus `position`, `names_note` and `place` (its place in the program, or null).
     * `late` are the existing rows that get a place now, `late_ids` their abstracts; `places`, `already`, `rooms` and `sessions` are the counts of the program.
     *
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, empty: int, records: int, notes: list<int>, late: array<int, array<string, mixed>>, late_ids: array<int, int>, places: int, already: int, rooms: int, sessions: int, found: array<int, array{?int, ?int}>}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(Conference $conference): array
    {
        $position = 0;
        $parsed = self::csv()->read(function (array $cells) use ($conference, &$position) {
            $values = self::check($cells, $conference);
            // The place among the non-empty rows. Only used when no row has a problem, so no row is missing.
            $position++;

            return is_array($values) ? $values + ['position' => $position] : $values;
        });
        $rows = $parsed['rows'];
        $problems = $parsed['problems'];

        // The same ID twice (any case): every row of it is a problem. The import cannot know which is right.
        $byRef = [];
        foreach ($rows as $number => $values) {
            $byRef[mb_strtolower($values['ref'])][] = $number;
        }
        foreach ($byRef as $numbers) {
            if (count($numbers) > 1) {
                foreach ($numbers as $number) {
                    $problems[$number] = 'same ID as row '.($numbers[0] === $number ? $numbers[1] : $numbers[0]);
                    unset($rows[$number]);
                }
            }
        }
        ksort($problems);

        // Already on this conference: skipped, not a problem. Compared without case and trailing spaces, as the
        // database key does and as the copy from submissions does (R5-14).
        $have = array_flip(self::existingRefs($conference));
        $existing = [];
        $late = [];
        foreach ($rows as $number => $values) {
            if (isset($have[mb_strtolower(trim($values['ref']))])) {
                $existing[] = $number;
                $late[$number] = $values;
                unset($rows[$number]);
            }
        }

        $notes = [];
        foreach ($rows as $number => $values) {
            if ($values['names_note']) {
                $notes[] = $number;
            }
        }

        // The places in the program (R4-17): of the new abstracts, and of those that are here already without one.
        // One that was taken down (hidden) stays out.
        $here = self::abstracts($conference);
        $placed = self::placedRefs($conference);
        $places = [];
        $already = 0;
        foreach ($rows + $late as $number => $values) {
            if ($values['place'] === null) {
                continue;
            }
            $ref = mb_strtolower(trim($values['ref']));
            if (isset($placed[$ref])) {
                $already++;
            } elseif (($here[$ref]->status ?? null) !== ConferenceAbstract::HIDDEN) {
                $places[$number] = $values['place'];
            }
        }
        ksort($places);
        $program = ImportPlaces::check($conference, $places);
        foreach ($program['refused'] as $number => $reason) {
            $problems[$number] = $reason;
            unset($rows[$number], $places[$number]);
        }
        ksort($problems);

        return ['rows' => $rows, 'problems' => $problems, 'existing' => $existing, 'empty' => $parsed['empty'],
            'records' => $parsed['records'], 'notes' => $notes,
            'late' => array_intersect_key($late, $places), 'late_ids' => array_map(fn (array $values) => $here[mb_strtolower(trim($values['ref']))]->id, array_intersect_key($late, $places)), 'places' => count($places), 'already' => $already, 'rooms' => $program['rooms'], 'sessions' => $program['sessions'], 'found' => $program['found']];
    }

    /**
     * What the trial run has shown and the import must find again (R1-93): the new talks, the talks that get a place (by id: another
     * talk can have the same ID by now) with the session and the room of it, and whether that place shows at once. A talk that the team took out or deleted since then would otherwise come back.
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    public static function plan(Conference $conference, array $file): array
    {
        return ['conference' => $conference->id, 'public' => $file['places'] > 0 && $conference->program_published_at !== null,
            'new' => array_keys($file['rows']), 'late' => $file['late_ids'], 'places' => $file['found']];
    }

    /** The refs of this conference, lower case and trimmed. @return list<string> */
    public static function existingRefs(Conference $conference): array
    {
        return ConferenceAbstract::query()->where('conference_id', $conference->id)->whereNotNull('ref')->pluck('ref')
            ->map(fn ($ref) => mb_strtolower(trim((string) $ref)))->all();
    }

    /** The abstracts of this conference by ref, lower case and trimmed. @return array<string, ConferenceAbstract> */
    public static function abstracts(Conference $conference): array
    {
        return ConferenceAbstract::query()->where('conference_id', $conference->id)->whereNotNull('ref')->get(['id', 'conference_id', 'ref', 'status', 'format'])
            ->keyBy(fn (ConferenceAbstract $abstract) => mb_strtolower(trim((string) $abstract->ref)))->all();
    }

    /** The refs of this conference that have a place in the program, lower case and trimmed, as keys. @return array<string, int> */
    public static function placedRefs(Conference $conference): array
    {
        return array_flip(ConferenceAbstract::query()->where('conference_id', $conference->id)->whereNotNull('ref')
            ->whereIn('id', ConferenceSlot::query()->whereNotNull('conference_abstract_id')->select('conference_abstract_id'))->pluck('ref')
            ->map(fn ($ref) => mb_strtolower(trim((string) $ref)))->all());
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
            maxRows: self::MAX_ROWS, bracketsInNames: true, unknownMessage: self::UNKNOWN_MESSAGE);
    }

    /**
     * @param  array<string, ?string>  $cells
     * @return array<string, mixed>|string the clean values, or the reason word
     */
    private static function check(array $cells, Conference $conference): array|string
    {
        $slug = (string) $conference->slug;
        foreach ($cells as $cell) {
            if ($cell !== null && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $cell)) {
                return 'control character in a field';
            }
        }
        foreach ($cells as $name => $cell) {
            if ($cell === null) {
                continue;
            }
            $cell = str_replace("\t", ' ', $cell);
            // Line breaks stay in the two cells that hold lines of their own.
            if ($name !== 'abstract' && $name !== 'references') {
                $cell = preg_replace('/\s+/u', ' ', $cell) ?? $cell;
            }
            $cells[$name] = StrictCsv::cell($cell);
        }

        // ID: ERNC27-012, the conference's own short name.
        $id = $cells['id'] ?? null;
        if ($id === null) {
            return 'ID missing';
        }
        if (preg_match('/^([A-Za-z0-9]{2,20})-(\d{1,6})$/', $id, $m) !== 1) {
            return 'ID not in the form ERNC27-012';
        }
        if (strtolower($m[1]) !== $slug) {
            return 'ID of another conference';
        }
        $ref = strtoupper($m[1]).'-'.$m[2];

        if (array_key_exists('conference', $cells) && mb_strtolower((string) $cells['conference']) !== $slug) {
            return 'conference not the one imported into';
        }
        if (array_key_exists('status', $cells) && mb_strtolower((string) $cells['status']) !== 'accepted') {
            return 'status not Accepted';
        }

        $title = $cells['title'] ?? null;
        if ($title === null) {
            return 'title missing';
        }
        if (mb_strlen($title) > ConferenceAbstract::TITLE_MAX) {
            return 'title too long';
        }

        $format = $cells['format'] ?? null;
        if ($format === null) {
            return 'format missing';
        }
        $format = self::FORMATS[mb_strtolower($format)] ?? null;
        if ($format === null) {
            return 'format not one of the five';
        }

        $byline = $cells['authors_byline'] ?? null;
        if ($byline === null) {
            return 'authors missing';
        }
        $people = AbstractImportText::byline($byline);
        if ($people['problem'] !== null) {
            return $people['problem'];
        }
        if ($people['byline'] === '') {
            return 'authors missing';
        }
        if (mb_strlen($people['byline']) > ConferenceAbstract::BYLINE_MAX) {
            return 'authors too long';
        }
        $names = $people['authors'];
        if (str_contains($byline, ';')) {
            if (count($names) > AbstractLists::MAX_AUTHORS) {
                return 'more than 30 authors';
            }
            if (! AbstractLists::namesFit($names)) {
                return 'author name too long';
            }
        }

        $text = $cells['abstract'] ?? null;
        if ($text === null) {
            return 'abstract missing';
        }
        $sections = AbstractLists::sections(AbstractImportText::sections($text));
        if ($sections === []) {
            return 'abstract missing';
        }
        if (count($sections) > AbstractLists::MAX_SECTIONS) {
            return 'more than 10 sections';
        }
        if (! AbstractLists::sectionsFit($sections)) {
            return 'section too long';
        }

        $keywords = AbstractLists::keywords($cells['keywords'] ?? '');
        if (count($keywords) > AbstractLists::MAX_KEYWORDS) {
            return 'more than 10 keywords';
        }
        if (! AbstractLists::keywordsFit($keywords)) {
            return 'keyword too long';
        }

        $references = AbstractLists::references($cells['references'] ?? '');
        if (count($references) > AbstractLists::MAX_REFERENCES) {
            return 'more than 80 references';
        }
        if (! AbstractLists::referencesFit($references)) {
            return 'reference too long';
        }

        $page = $cells['page'] ?? null;
        if ($page !== null) {
            if (preg_match('/^\d{1,4}$/', $page) !== 1 || (int) $page < 1 || (int) $page > 2000) {
                return 'page not a whole number from 1 to 2000';
            }
            $page = (int) $page;
        }

        $place = $cells['session_details'] ?? null;
        if ($place !== null) {
            $place = ImportPlaces::parse($place, $conference);
            if (is_string($place)) {
                return $place;
            }
        }

        return [
            'ref' => $ref,
            'title' => $title,
            'byline' => $people['byline'],
            'authors' => $names,
            'sections' => $sections,
            'keywords' => $keywords,
            'references' => $references,
            'format' => $format,
            'book_page' => $page,
            'names_note' => ! $people['found'],
            'place' => $place,
            'withheld' => WithheldTalks::isWithheld($title),
        ];
    }
}
