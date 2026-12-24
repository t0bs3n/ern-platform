<?php

namespace App\Atlas;

use App\Members\MemberImportException;
use App\Members\StrictCsv;

/**
 * Reads and checks which work cites which, and which read alike (R9-10). It writes nothing. Everything it reports is a row
 * number and a fixed word, never an id. The layout is written in docs/DEPLOY.md.
 */
final class LiteratureLinksFile
{
    public const PATH = 'imports/literature-links.csv';

    public const COLUMNS = ['from', 'to', 'kind'];

    public const KINDS = ['cites', 'similar'];

    public const MAX_ROWS = 150000;

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_SIMILAR = 8;

    /**
     * The rows come as "from to kind" with the number of the row: one array for each of 150,000 rows would not fit into
     * the memory of the server.
     *
     * @return array{rows: array<string, int>, problems: array<int, string>, empty: int, records: int, twice: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $links = $similar = [];
        $good = $twice = 0;
        $file = self::csv()->read(function (array $cells) use (&$links, &$similar, &$good, &$twice): array|string {
            foreach (['from', 'to'] as $column) {
                if ($cells[$column] === null) {
                    return $column.' missing';
                }
                if (preg_match(LiteraturePeopleFile::ID, $cells[$column]) !== 1) {
                    return $column.' not in the form';
                }
            }
            if (! in_array($cells['kind'], self::KINDS, true)) {
                return 'kind not cites or similar';
            }
            if ($cells['from'] === $cells['to']) {
                return 'from and to are the same';
            }
            $link = $cells['from'].' '.$cells['to'].' '.$cells['kind'];
            if (isset($links[$link])) {
                $twice++;
                $good++;

                return [];
            }
            if ($cells['kind'] === 'similar' && ($similar['k'.$cells['from']] = ($similar['k'.$cells['from']] ?? 0) + 1) > self::MAX_SIMILAR) {
                return 'more than '.self::MAX_SIMILAR.' similar';
            }
            $links[$link] = $good++;

            return [];
        });

        // The check does not know the number of its row, only how many good ones came before.
        $numbers = array_keys($file['rows']);
        foreach ($links as $link => $position) {
            $links[$link] = $numbers[$position];
        }

        return ['rows' => $links, 'twice' => $twice] + $file;
    }

    public static function csv(): StrictCsv
    {
        return new StrictCsv(self::PATH, 'shared/storage/app/private/'.self::PATH, self::COLUMNS, self::COLUMNS, [],
            'The first row must name the 3 columns of the links file (docs/DEPLOY.md). Nothing was imported.',
            'the columns this import knows', 'Nothing was imported.', maxRows: self::MAX_ROWS,
            unknownMessage: 'The file has a column the import does not know (column %d). Remove it and try again. Nothing was imported.', maxBytes: self::MAX_BYTES);
    }
}
