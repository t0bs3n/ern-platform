<?php

namespace App\Atlas;

use App\Database\PublicationCells;
use App\Database\PublicationImportFile;
use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\ConferenceAbstract;

/**
 * Reads and checks the topics and people of the ERN conference abstracts (R9-10). It writes nothing. Everything it reports
 * is a row number and a fixed word, never a cell. The layout is written in docs/DEPLOY.md.
 */
final class LiteratureAbstractsFile
{
    public const PATH = 'imports/literature-abstracts.csv';

    public const COLUMNS = ['literature_id', 'conference', 'title', 'topics', 'themes', 'method', 'countries', 'people'];

    /**
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $seen = [];

        return self::csv()->read(function (array $cells) use (&$seen): array|string {
            $row = self::check($cells);
            if (is_string($row)) {
                return $row;
            }
            if (isset($seen['k'.$row['literature_id']])) {
                return 'literature id twice in the file';
            }
            $seen['k'.$row['literature_id']] = true;

            return $row;
        });
    }

    public static function csv(): StrictCsv
    {
        return new StrictCsv(self::PATH, 'shared/storage/app/private/'.self::PATH, self::COLUMNS, self::COLUMNS, [],
            'The first row must name the 8 columns of the abstracts file (docs/DEPLOY.md). Nothing was imported.',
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
        $problem = match (true) {
            $cells['literature_id'] === null => 'literature id missing',
            preg_match(LiteraturePeopleFile::ID, $cells['literature_id']) !== 1 => 'literature id not in the form',
            $cells['conference'] === null => 'conference missing',
            preg_match('/\A[a-z0-9-]{1,40}\z/', $cells['conference']) !== 1 => 'conference not in the form',
            $cells['title'] === null => 'title missing',
            mb_strlen($cells['title']) > ConferenceAbstract::TITLE_MAX => 'title too long',
            PublicationImportFile::foldedTitle($cells['title']) === '' => 'title has no letters or digits',
            default => null,
        };

        $atlas = $problem ?? LiteratureWorksFile::atlas($cells);

        return is_string($atlas) ? $atlas : ['literature_id' => $cells['literature_id'], 'conference' => $cells['conference'], 'title' => $cells['title']] + $atlas;
    }
}
