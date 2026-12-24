<?php

namespace App\Atlas;

use App\Database\PublicationCells;
use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\Researcher;

/**
 * Reads and checks the people of the literature database (R9-09). It writes nothing. Everything it reports is a row
 * number and a fixed word, never a cell. The layout is written in docs/DEPLOY.md ("Importing the literature database").
 */
final class LiteraturePeopleFile
{
    public const PATH = 'imports/literature-people.csv';

    public const COLUMNS = ['person', 'name', 'family_name', 'institution', 'orcid', 'objected'];

    public const ID = '/\A[a-z0-9-]{1,32}\z/';

    public const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * @return array{rows: array<int, array{person: string, name: string, family_name: string, institution: ?string, orcid: ?string, objected: bool}>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $seen = ['person' => [], 'orcid' => []];

        return self::csv()->read(function (array $cells) use (&$seen): array|string {
            $row = self::check($cells);
            if (is_string($row)) {
                return $row;
            }
            foreach (['person' => 'person twice in the file', 'orcid' => 'ORCID twice in the file'] as $column => $word) {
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
            'The first row must name the columns '.implode(', ', self::COLUMNS).' (docs/DEPLOY.md). Nothing was imported.',
            'the columns this import knows', 'Nothing was imported.',
            unknownMessage: 'The file has a column the import does not know (column %d). Remove it and try again. Nothing was imported.', maxBytes: self::MAX_BYTES);
    }

    /** What is wrong with a name, as a fixed word, or null. The form under People uses it too (R9-13). */
    public static function nameProblem(?string $name, ?string $familyName): ?string
    {
        return match (true) {
            $name === null => 'name missing',
            mb_strlen($name) > 150 => 'name too long',
            preg_match('/\p{L}/u', $name) !== 1 => 'name without letters',
            str_contains($name, ',') => 'comma in name',
            preg_match('/\A(?:dr|prof|professor|mr|mrs|ms)\b/iu', $name) === 1 => 'title in name',
            $familyName === null => 'family name missing',
            mb_strlen($familyName) > 100 => 'family name too long',
            preg_match('/\p{L}/u', $familyName) !== 1 => 'family name without letters',
            default => null,
        };
    }

    /**
     * @param  array<string, ?string>  $cells
     * @return array{person: string, name: string, family_name: string, institution: ?string, orcid: ?string, objected: bool}|string
     */
    private static function check(array $cells): array|string
    {
        $cells = PublicationCells::clean($cells);
        if (is_string($cells)) {
            return $cells;
        }
        $objected = mb_strtolower((string) $cells['objected']);

        return match (true) {
            $cells['person'] === null => 'person id missing',
            preg_match(self::ID, $cells['person']) !== 1 => 'person id not in the form',
            ($problem = self::nameProblem($cells['name'], $cells['family_name'])) !== null => $problem,
            mb_strlen((string) $cells['institution']) > 200 => 'institution too long',
            $cells['orcid'] !== null && preg_match(Researcher::ORCID, $cells['orcid']) !== 1 => 'ORCID not in the form',
            ! in_array($objected, ['', 'yes'], true) => 'objected not yes or empty',
            default => ['person' => $cells['person'], 'name' => $cells['name'], 'family_name' => $cells['family_name'],
                'institution' => $cells['institution'], 'orcid' => $cells['orcid'], 'objected' => $objected === 'yes'],
        };
    }
}
