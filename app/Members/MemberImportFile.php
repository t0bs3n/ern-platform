<?php

namespace App\Members;

use App\Models\User;
use App\Rules\SendableAddress;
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

    public const MAX_BYTES = StrictCsv::MAX_BYTES;

    public const MAX_ROWS = StrictCsv::MAX_ROWS;

    public const REQUIRED = ['first_name', 'last_name', 'email'];

    public const COLUMNS = [
        'first_name', 'last_name', 'email', 'institution', 'country', 'city', 'career_stage',
        'interests', 'orcid', 'discord_name', 'member_since',
        'kind', 'honorary',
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
        'kind' => ['In' => 'kind must be ordinary or extraordinary'],
        'honorary' => ['In' => 'honorary must be yes, no or empty'],
    ];

    private const FALLBACK = [
        'email' => 'e-mail address not valid',
        'member_since' => 'member since not a date like 2019-03-14, from 2000 until today',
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
        $csv = self::csv();
        $parsed = $csv->read(fn (array $cells) => self::check($cells));
        $rows = $parsed['rows'];
        $problems = $parsed['problems'];
        $empty = $parsed['empty'];
        $row = $parsed['records'] + 1;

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

    /**
     * What the trial run has shown and the import must find again (R1-93): which rows become members. A row that was skipped, because its
     * address was on the platform, would otherwise become a second account when that member takes a new address in between.
     *
     * @param  array<int, mixed>  $rows
     * @return list<int>
     */
    public static function plan(array $rows): array
    {
        $numbers = array_keys($rows);
        sort($numbers);

        return $numbers;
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
        // A second run would delete it unread: the import runs once.
        return self::csv()->wasReplaced()
            ? 'A new file was placed while this ran. It was not read and is still on the server. The import runs once: delete the file with the file manager, and add missing members by hand.'
            : self::csv()->leftBehind();
    }

    private static function csv(): StrictCsv
    {
        return new StrictCsv(self::PATH, self::SHOWN_PATH, self::COLUMNS, self::REQUIRED, self::ALIASES, self::HEADER_MESSAGE,
            'the columns this import knows', 'Nothing was imported.');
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
        foreach (['kind', 'honorary'] as $field) {
            if ($values[$field] !== null) {
                $values[$field] = Str::lower($values[$field]);
            }
        }
        $validator = Validator::make($values, [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', new SendableAddress, 'max:255', 'not_regex:/\.invalid$/i'],
            'institution' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'career_stage' => ['nullable', Rule::in(User::CAREER_STAGES)],
            'interests' => ['nullable', 'string', 'max:1000'],
            'orcid' => ['nullable', 'string', 'regex:/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/'],
            'discord_name' => ['nullable', 'string', 'max:100'],
            'member_since' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:today'],
            'kind' => ['nullable', Rule::in(array_map(fn (MembershipKind $k) => $k->value, MembershipKind::cases()))],
            'honorary' => ['nullable', Rule::in(['yes', 'no'])],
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

    /** Whether an e-mail can be sent to this address. The kinds file (MembershipKindsFile) asks the same. */
    public static function addressable(string $email): bool
    {
        try {
            new Address($email);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
