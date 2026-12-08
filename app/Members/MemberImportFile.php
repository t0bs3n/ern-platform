<?php

namespace App\Members;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Reads and checks the member file of the old list (R1-19). It writes nothing. Used by the trial run and by the
 * import alike, so both see the same rows.
 *
 * The file has a fixed place and name (`storage/app/private/imports/members.csv`), so nothing can point elsewhere.
 * It is strict: one bad row stops the whole import. Everything this class reports is a row number and a fixed
 * word. A cell, a name, an address or the text of a column name never appears in a message.
 */
final class MemberImportFile
{
    public const PATH = 'imports/members.csv';

    public const SHOWN_PATH = 'shared/storage/app/private/imports/members.csv';

    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    public const REQUIRED = ['first_name', 'last_name', 'email'];

    public const COLUMNS = [
        'first_name', 'last_name', 'email', 'institution', 'country', 'city', 'career_stage',
        'interests', 'orcid', 'discord_name', 'member_since',
    ];

    private const ALIASES = ['e_mail' => 'email', 'research_interests' => 'interests', 'discord' => 'discord_name'];

    private const HEADER_MESSAGE = 'The first row must name the columns first_name, last_name and email (docs/DEPLOY.md). Nothing was imported.';

    /** The word for the first rule that failed, per field. Fields not listed use FALLBACK. */
    private const WORDS = [
        'first_name' => ['Required' => 'first name missing', 'Max' => 'first name too long'],
        'last_name' => ['Required' => 'last name missing', 'Max' => 'last name too long'],
        'email' => ['Required' => 'e-mail address missing'],
        'institution' => ['Max' => 'institution too long'],
        'country' => ['Max' => 'country too long'],
        'city' => ['Max' => 'city too long'],
        'career_stage' => ['In' => 'career stage not one of the six'],
        'interests' => ['Max' => 'interests too long'],
        'orcid' => ['Regex' => 'ORCID not in the form 0000-0000-0000-0000'],
        'discord_name' => ['Max' => 'Discord name too long'],
    ];

    private const FALLBACK = [
        'email' => 'e-mail address not valid',
        'member_since' => 'member since not a date',
    ];

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1.
     *
     * @return array{rows: array<int, array<string, ?string>>, problems: array<int, string>, existing: list<int>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $content = self::content();
        [$header, $delimiter] = self::header($content);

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
            if ($row - 1 > self::MAX_ROWS) {
                fclose($stream);
                throw new MemberImportException('The file has more than '.self::MAX_ROWS.' rows. Nothing was imported.');
            }
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                $empty++;

                continue;
            }
            if (count($cells) > count($header)) {
                $problems[$row] = 'cannot be read';

                continue;
            }
            $cells = array_pad($cells, count($header), null);
            $result = self::check(array_combine($header, array_map(fn ($c) => self::cell($c), $cells)));
            if (is_string($result)) {
                $problems[$row] = $result;
            } else {
                $rows[$row] = $result;
            }
        }
        fclose($stream);

        // The same address twice: every row of it is a problem, the first one too. The import cannot know which is right.
        $byAddress = [];
        foreach ($rows as $number => $values) {
            $byAddress[Str::lower(trim($values['email']))][] = $number;
        }
        foreach ($byAddress as $numbers) {
            if (count($numbers) > 1) {
                foreach ($numbers as $number) {
                    $problems[$number] = 'same e-mail address as row '.($numbers[0] === $number ? $numbers[1] : $numbers[0]);
                    unset($rows[$number]);
                }
            }
        }
        ksort($problems);

        // Already on the platform (any account, also an ended one): skipped, not a problem. Asked of the database
        // row by row, so that its own comparison (collation) decides, as in the import itself.
        $existing = [];
        foreach ($rows as $number => $values) {
            if (User::where('email', Str::lower(trim($values['email'])))->exists()) {
                $existing[] = $number;
                unset($rows[$number]);
            }
        }

        return ['rows' => $rows, 'problems' => $problems, 'existing' => $existing, 'empty' => $empty, 'records' => $row - 1];
    }

    public static function delete(): bool
    {
        return Storage::disk('local')->delete(self::PATH);
    }

    public static function exists(): bool
    {
        $path = Storage::disk('local')->path(self::PATH);

        return is_link($path) || file_exists($path);
    }

    private static function content(): string
    {
        $path = Storage::disk('local')->path(self::PATH);

        if (is_link($path) || is_link(dirname($path))) {
            throw new MemberImportException('The file or its folder is a link, not a real file. Nothing was imported. Nothing was imported.');
        }
        if (! is_file($path)) {
            throw new MemberImportException('There is no file at '.self::SHOWN_PATH.'. Place it there with the file manager.');
        }
        if (filesize($path) > self::MAX_BYTES) {
            throw new MemberImportException('The file is larger than 2 MB. Nothing was imported.');
        }

        $content = (string) file_get_contents($path);
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new MemberImportException('The file is not saved as UTF-8. In the spreadsheet choose "CSV UTF-8" when saving. Nothing was imported.');
        }

        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }

    /**
     * The column names of the first row, and the delimiter that gives them.
     *
     * @return array{list<string>, string}
     */
    private static function header(string $content): array
    {
        $unknown = null;
        foreach ([',', ';'] as $delimiter) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $content);
            rewind($stream);
            $cells = fgetcsv($stream, null, $delimiter, '"', '') ?: [];
            fclose($stream);

            $names = array_map(fn ($c) => self::columnName((string) $c), $cells);
            if (count(array_intersect(self::REQUIRED, $names)) !== count(self::REQUIRED) || count($names) !== count(array_unique($names))) {
                continue;
            }
            foreach ($names as $index => $name) {
                if (! in_array($name, self::COLUMNS, true)) {
                    $unknown ??= $index + 1;

                    continue 2;
                }
            }

            return [$names, $delimiter];
        }

        throw new MemberImportException($unknown !== null
            ? 'Column '.$unknown.' is not one of the columns this import knows. Remove it from the file. Nothing was imported.'
            : self::HEADER_MESSAGE);
    }

    private static function columnName(string $cell): string
    {
        $name = preg_replace('/[\s\-]+/u', '_', trim(Str::lower($cell))) ?? '';

        return self::ALIASES[$name] ?? $name;
    }

    /** Trimmed; empty becomes null. */
    private static function cell(?string $cell): ?string
    {
        $cell = trim((string) $cell);

        return $cell === '' ? null : $cell;
    }

    /**
     * @param  array<string, ?string>  $values
     * @return array<string, ?string>|string the clean values, or the reason word
     */
    private static function check(array $values): array|string
    {
        // Line breaks and tabs in the interests become one space. Any other control character is refused.
        if (isset($values['interests'])) {
            $values['interests'] = preg_replace('/\s+/u', ' ', $values['interests']);
        }
        foreach ($values as $value) {
            if ($value !== null && preg_match('/[\x00-\x1F\x7F]/', $value)) {
                return 'control character in a field';
            }
        }

        $values += array_fill_keys(self::COLUMNS, null);
        $validator = Validator::make($values, [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255', 'not_regex:/\.invalid$/i'],
            'institution' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'career_stage' => ['nullable', Rule::in(User::CAREER_STAGES)],
            'interests' => ['nullable', 'string', 'max:1000'],
            'orcid' => ['nullable', 'string', 'regex:/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/'],
            'discord_name' => ['nullable', 'string', 'max:100'],
            'member_since' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:today'],
        ]);

        // The mailer must be able to address it too (a stricter check than the validation rule).
        if (! $validator->fails() && ! self::addressable((string) $values['email'])) {
            return 'e-mail address not valid';
        }

        if ($validator->fails()) {
            $failed = $validator->failed();
            foreach (self::COLUMNS as $field) {
                if (isset($failed[$field])) {
                    return self::WORDS[$field][array_key_first($failed[$field])] ?? (self::FALLBACK[$field] ?? 'cannot be read');
                }
            }

            return 'cannot be read';
        }

        return $values;
    }

    private static function addressable(string $email): bool
    {
        try {
            new Address($email);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
