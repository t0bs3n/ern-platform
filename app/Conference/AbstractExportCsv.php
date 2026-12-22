<?php

namespace App\Conference;

use App\Members\MemberListCsv;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The accepted submissions of a conference as one spreadsheet file, for whoever lays out the Book of Abstracts (R5-15). The
 * columns are those of the abstract import (R4-08, docs/DEPLOY.md), so the import can read the file. The texts are the ones the
 * authors sent; corrections under Abstracts are not in it.
 *
 * Never an e-mail address, a review, a decision, the strand or the days: only the columns in `READ` leave the database. A person's
 * own submission is left out (nobody handles their own), and so is one whose abstract was hidden or deleted. Both are counted,
 * so the page and the file name can say so.
 */
final class AbstractExportCsv
{
    /** The names of the import's columns as the export of the old site writes them. */
    public const COLUMNS = ['ID', 'Conference', 'Status', 'Title', 'Format', 'Authors (byline)', 'Abstract', 'Keywords', 'References', 'Page', 'Session details'];

    private const READ = ['id', 'reference', 'title', 'format', 'author_name', 'affiliation', 'coauthors', 'sections', 'keywords', 'reference_list'];

    /** @return array{file: int, own: int, down: int} the rows in the file, the person's own ones and those taken down */
    public static function counts(Conference $conference, User $person): array
    {
        $own = SubmissionConflicts::ownedBy($person)->select('id');
        $others = AbstractFromSubmission::acceptedAndSent($conference)->whereNotIn('id', $own);

        return [
            'file' => self::rows($conference, $person)->count(),
            'own' => AbstractFromSubmission::acceptedAndSent($conference)->whereIn('id', $own)->count(),
            'down' => self::takenDown($others)->count(),
        ];
    }

    /** The whole file as text: complete, or an error, but never a short file that looks complete. */
    public static function build(Conference $conference, User $person): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::COLUMNS, ',', '"', '');

        $references = self::rows($conference, $person)->pluck('reference', 'id')->map(fn ($reference) => (string) $reference)->all();
        uasort($references, strnatcmp(...));
        foreach (array_chunk(array_keys($references), 50) as $ids) {
            $rows = Submission::query()->whereIn('id', $ids)->get(self::READ)->keyBy('id');
            foreach ($ids as $id) {
                if ($rows->has($id)) {
                    fputcsv($out, array_map(self::harmless(...), self::cells($rows->get($id), $conference)), ',', '"', '');
                }
            }
        }

        rewind($out);
        $text = (string) stream_get_contents($out);
        fclose($out);

        return $text;
    }

    /** @return Builder<Submission> */
    private static function rows(Conference $conference, User $person): Builder
    {
        $down = self::takenDown(AbstractFromSubmission::acceptedAndSent($conference))->select('id');

        return AbstractFromSubmission::acceptedAndSent($conference)
            ->whereNotIn('id', SubmissionConflicts::ownedBy($person)->select('id'))
            ->whereNotIn('id', $down);
    }

    /**
     * Those whose abstract is hidden, or was deleted after it was made.
     *
     * @param  Builder<Submission>  $query
     * @return Builder<Submission>
     */
    private static function takenDown(Builder $query): Builder
    {
        return $query->where(fn (Builder $down) => $down
            ->whereHas('conferenceAbstract', fn (Builder $abstract) => $abstract->where('status', ConferenceAbstract::HIDDEN))
            ->orWhere(fn (Builder $deleted) => $deleted->whereNotNull('abstract_made_at')->whereNull('conference_abstract_id')));
    }

    /** @return list<string> */
    private static function cells(Submission $row, Conference $conference): array
    {
        $values = AbstractFromSubmission::attributes($row);
        $start = [self::line((string) $row->reference), self::line((string) $conference->name), 'Accepted'];
        if ($values === null) {
            // A row that does not fit an abstract (written past the form) keeps its line, so the gap is seen and not forgotten.
            return [...$start, '', '', '', '', '', '', '', ''];
        }

        return [
            ...$start,
            self::line($values['title']),
            ucwords((string) array_search($values['format'], AbstractImportFile::FORMATS, true)),
            self::authors($row),
            self::abstract($values['sections']),
            self::line(implode(', ', $values['keywords'])),
            implode("\n", array_map(self::line(...), $values['references'])),
            '',
            '',
        ];
    }

    /**
     * One author after the other, "Name, Institution", with a semicolon between them. Built from the submission itself: a finished
     * line cannot be cut back into authors. A semicolon at the end tells the import that a single author is one author.
     */
    private static function authors(Submission $row): string
    {
        $pieces = [];
        foreach ([trim((string) $row->author_name).', '.trim((string) $row->affiliation), ...SubmissionForm::lines((string) $row->coauthors)] as $piece) {
            // A semicolon inside an institution would make a second author of it.
            $piece = str_replace(';', ',', trim(self::line($piece), ' ,;'));
            if ($piece !== '') {
                $pieces[] = $piece;
            }
        }

        return count($pieces) === 1 ? $pieces[0].';' : implode('; ', $pieces);
    }

    /** @param  list<array{heading: string, text: string}>  $sections */
    private static function abstract(array $sections): string
    {
        $parts = [];
        foreach ($sections as $section) {
            $lines = explode("\n", self::clean($section['text']));
            foreach ($lines as $number => $line) {
                // "Limitations: ..." at the start of a later line would become a section of its own when the file is imported. The
                // no-break space in front is not seen and prevents that. The first line stands behind the heading.
                if (($number > 0 || $section['heading'] === '') && AbstractImportText::headingOf(trim(AbstractImportText::unbold($line))) !== null) {
                    $lines[$number] = "\u{00A0}".ltrim($line);
                }
            }
            $parts[] = ($section['heading'] === '' ? '' : self::line($section['heading']).': ').implode("\n", $lines);
        }

        return implode("\n\n", $parts);
    }

    /**
     * No cell starts a formula, and no piece of a cell either: a German spreadsheet program that opens the file by a double click cuts
     * it at semicolons and line breaks, so a sign behind one of those would start a cell too (also with quotation marks before it).
     */
    private static function harmless(string $cell): string
    {
        return MemberListCsv::safe(preg_replace('/([;\n][\s\x{00A0}\x{3000}"]*)(?=[=+\-@＝＋－＠])/u', "$1'", $cell) ?? throw new \UnexpectedValueException('A cell of the export could not be read.'));
    }

    /** One line, single spaces. */
    private static function line(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::clean($text)) ?? $text);
    }

    /** Without control characters, which the import refuses; line breaks stay. */
    private static function clean(string $text): string
    {
        return trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', str_replace(["\r\n", "\r"], "\n", $text)) ?? $text);
    }
}
