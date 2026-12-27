<?php

namespace App\Members;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The reading rules shared by the strict files that Tobi places on the server himself (the member file of R1-19,
 * the kinds file of R8-02). It writes nothing. The file has a fixed place and name, so nothing can point elsewhere.
 * Everything it reports is a row number and a fixed word: a cell, a name, an address or the text of a column name
 * never appears in a message.
 */
final class StrictCsv
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    public const SHORT_ROW = 'fewer cells than the first row';

    /**
     * @param  string  $path  relative to the private disk
     * @param  string  $shownPath  the same place as Tobi sees it in the file manager
     * @param  list<string>  $columns  the columns the file may have
     * @param  list<string>  $required  the columns it must have
     * @param  array<string, string>  $aliases
     * @param  string  $knownWords  how an unknown column is described: "the columns this import knows"
     * @param  string  $nothing  the closing words of a refusal: "Nothing was imported."
     * @param  int  $maxRows  records after the column-name row (the abstract import allows fewer than the member files)
     * @param  bool  $bracketsInNames  brackets in a column name count as spaces ("Authors (byline)" is authors_byline)
     * @param  ?string  $unknownMessage  a sprintf format with %d for the column number; replaces the default words
     * @param  int  $maxBytes  the largest file; the refusal names this size
     */
    public function __construct(
        private readonly string $path,
        private readonly string $shownPath,
        private readonly array $columns,
        private readonly array $required,
        private readonly array $aliases,
        private readonly string $headerMessage,
        private readonly string $knownWords,
        private readonly string $nothing,
        private readonly int $maxRows = self::MAX_ROWS,
        private readonly bool $bracketsInNames = false,
        private readonly ?string $unknownMessage = null,
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {}

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1. $check gets the cells by column name
     * (trimmed, empty as null) and returns the clean values or the reason word. The check is called once for each
     * non-empty row that fits the header, in order.
     *
     * @param  callable(array<string, ?string>): (array<string, ?string>|string)  $check
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public function read(callable $check): array
    {
        $content = $this->content();
        [$header, $delimiter] = $this->header($content);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        fgetcsv($stream, null, $delimiter, '"', '');

        $rows = [];
        $problems = [];
        $empty = 0;
        $row = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $row++;
            if ($row - 1 > $this->maxRows) {
                fclose($stream);
                throw new MemberImportException('The file has more than '.$this->maxRows.' rows. '.$this->nothing);
            }
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                $empty++;

                continue;
            }
            if (count($cells) > count($header)) {
                $problems[$row] = 'cannot be read';

                continue;
            }
            // A row that ends too early is cut off or was saved badly. Its missing cells must never count as empty ones: an empty cell can
            // mean "no" (R1-92).
            if (count($cells) < count($header)) {
                $problems[$row] = self::SHORT_ROW;

                continue;
            }
            $result = $check(array_combine($header, array_map(fn ($c) => self::cell($c), $cells)));
            if (is_string($result)) {
                $problems[$row] = $result;
            } else {
                $rows[$row] = $result;
            }
        }
        fclose($stream);

        return ['rows' => $rows, 'problems' => $problems, 'empty' => $empty, 'records' => $row - 1];
    }

    /**
     * The same, and a value that stands in one of the named columns twice is a problem of the later row. An empty value never counts.
     *
     * @param  callable(array<string, ?string>): (array<string, mixed>|string)  $check
     * @param  array<string, string>  $unique  column => the reason word
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public function readUnique(callable $check, array $unique): array
    {
        $seen = [];

        return $this->read(function (array $cells) use ($check, $unique, &$seen): array|string {
            $row = $check($cells);
            if (is_string($row)) {
                return $row;
            }
            foreach ($unique as $column => $word) {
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

    /** Deletes the file. If this run read a file and another one lies there now, nobody has read that one: it stays (R1-66). */
    public function delete(): bool
    {
        if ($this->wasReplaced()) {
            return false;
        }

        return Storage::disk('local')->delete($this->path);
    }

    /** True when another file lies there than the one this run read. */
    public function wasReplaced(): bool
    {
        $read = self::readSum($this->path);
        $path = Storage::disk('local')->path($this->path);

        return $read !== null && is_file($path) && @hash_file('sha256', $path) !== $read;
    }

    /** What to say when the file is still there after an import. */
    public function leftBehind(): string
    {
        return $this->wasReplaced()
            ? 'A new file was placed while this ran. It was not read and is still on the server: start again with a trial run, or delete it with the file manager.'
            : 'The file could not be deleted: delete it now with the file manager.';
    }

    /** The checksum of the content that this run has read from this place, or null when it has read none. */
    public static function readSum(string $path): ?string
    {
        return app()->bound(self::readKey($path)) ? app(self::readKey($path)) : null;
    }

    /** Where this run remembers which content it read. The importers make a new object for each step. */
    private static function readKey(string $path): string
    {
        return 'ern.csv-read.'.$path;
    }

    public function exists(): bool
    {
        $path = Storage::disk('local')->path($this->path);

        return is_link($path) || file_exists($path);
    }

    /** Trimmed; empty becomes null. */
    public static function cell(?string $cell): ?string
    {
        $cell = trim((string) $cell);

        return $cell === '' ? null : $cell;
    }

    private function content(): string
    {
        $path = Storage::disk('local')->path($this->path);

        if (is_link($path) || is_link(dirname($path))) {
            throw new MemberImportException('The file or its folder is a link, not a real file. '.$this->nothing);
        }
        if (! is_file($path)) {
            throw new MemberImportException('There is no file at '.$this->shownPath.'. Place it there with the file manager.');
        }
        if (filesize($path) > $this->maxBytes) {
            throw new MemberImportException('The file is larger than '.intdiv($this->maxBytes, 1024 * 1024).' MB. '.$this->nothing);
        }

        $content = (string) file_get_contents($path);
        app()->instance(self::readKey($this->path), hash('sha256', $content));
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new MemberImportException('The file is not saved as UTF-8. In the spreadsheet choose "CSV UTF-8" when saving. '.$this->nothing);
        }

        // A file that was cut off inside a quoted cell reads as one shorter file without a single problem (R1-86).
        if (substr_count($content, '"') % 2 !== 0) {
            throw new MemberImportException('The file has an odd number of quotation marks, so it is probably not complete. Save it again in the spreadsheet and upload it again. '.$this->nothing);
        }

        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }

    /**
     * The column names of the first row, and the delimiter that gives them.
     *
     * @return array{list<string>, string}
     */
    private function header(string $content): array
    {
        $unknown = null;
        foreach ([',', ';'] as $delimiter) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $content);
            rewind($stream);
            $cells = fgetcsv($stream, null, $delimiter, '"', '') ?: [];
            fclose($stream);

            $names = array_map(fn ($c) => $this->columnName((string) $c), $cells);
            // Columns that were emptied but not deleted.
            if (count($names) > 1 && count(array_keys($names, '', true)) > 0 && array_diff($this->required, $names) === []) {
                throw new MemberImportException('Column '.(array_search('', $names, true) + 1).' has no name in the first row. Delete the empty columns in the spreadsheet and save the file again. '.$this->nothing);
            }
            if (count(array_intersect($this->required, $names)) !== count($this->required) || count($names) !== count(array_unique($names))) {
                continue;
            }
            foreach ($names as $index => $name) {
                if (! in_array($name, $this->columns, true)) {
                    $unknown ??= $index + 1;

                    continue 2;
                }
            }

            return [$names, $delimiter];
        }

        throw new MemberImportException($unknown !== null
            ? ($this->unknownMessage !== null
                ? sprintf($this->unknownMessage, $unknown)
                : 'Column '.$unknown.' is not one of '.$this->knownWords.'. Remove it from the file. '.$this->nothing)
            : $this->headerMessage);
    }

    private function columnName(string $cell): string
    {
        if ($this->bracketsInNames) {
            $name = trim(preg_replace('/[\s\-()]+/u', '_', trim(Str::lower($cell))) ?? '', '_');

            return $this->aliases[$name] ?? $name;
        }
        $name = preg_replace('/[\s\-]+/u', '_', trim(Str::lower($cell))) ?? '';

        return $this->aliases[$name] ?? $name;
    }
}
