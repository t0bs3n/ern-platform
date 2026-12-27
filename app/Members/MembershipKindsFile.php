<?php

namespace App\Members;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Reads and checks the kinds file of the board (R8-02): `storage/app/private/imports/membership-kinds.csv`, placed
 * on the live server by Tobi himself. It writes nothing. The reading rules are those of the member file
 * (StrictCsv). One bad row stops the whole file. Everything reported is a row number and a fixed word: a cell, a
 * name, an address or the text of a column name never appears.
 *
 * Columns: email, kind (ordinary or extraordinary) and, optionally, honorary (yes, no or empty).
 */
final class MembershipKindsFile
{
    public const PATH = 'imports/membership-kinds.csv';

    public const SHOWN_PATH = 'shared/storage/app/private/imports/membership-kinds.csv';

    public const REQUIRED = ['email', 'kind'];

    public const COLUMNS = ['email', 'kind', 'honorary'];

    /** The honorary value of a row when the file has no honorary column: the mark is left as it is. */
    public const KEEP = 'keep';

    private const ALIASES = ['e_mail' => 'email'];

    private const HEADER_MESSAGE = 'The first row must name the columns email and kind (docs/DEPLOY.md). Nothing was changed.';

    /**
     * Rows are numbered as a spreadsheet shows them: the column-name row is 1. A row's values: `email` (lower-cased),
     * `kind`, `honorary` (`yes`, `no` or KEEP) and `id` (the member).
     *
     * @return array{rows: array<int, array{email: string, kind: string, honorary: string, id: int}>, problems: array<int, string>, empty: int, records: int}
     *
     * @throws MemberImportException when the file cannot be used at all
     */
    public static function read(): array
    {
        $parsed = self::csv()->read(fn (array $cells) => self::check($cells));
        $rows = $parsed['rows'];
        $problems = $parsed['problems'];

        // The same address twice: every row of it is a problem, the first one too.
        $byAddress = [];
        foreach ($rows as $number => $values) {
            $byAddress[$values['email']][] = $number;
        }
        foreach ($byAddress as $numbers) {
            if (count($numbers) > 1) {
                foreach ($numbers as $number) {
                    $problems[$number] = 'same e-mail address as row '.($numbers[0] === $number ? $numbers[1] : $numbers[0]);
                    unset($rows[$number]);
                }
            }
        }

        // Asked of the database row by row, so that its own comparison (collation) decides, as in the member import.
        // Only an approved member whose membership has not ended counts.
        $byMember = [];
        foreach ($rows as $number => $values) {
            $id = User::where('email', $values['email'])->whereNotNull('approved_at')->whereNull('membership_ended_at')->value('id');
            if ($id === null) {
                $problems[$number] = 'no member with this e-mail address';
                unset($rows[$number]);

                continue;
            }
            $rows[$number]['id'] = (int) $id;
            $byMember[(int) $id][] = $number;
        }
        // Two addresses that the database treats as one member.
        foreach ($byMember as $numbers) {
            if (count($numbers) > 1) {
                foreach ($numbers as $number) {
                    $problems[$number] = 'same member as row '.($numbers[0] === $number ? $numbers[1] : $numbers[0]);
                    unset($rows[$number]);
                }
            }
        }
        ksort($problems);
        ksort($rows);

        return ['rows' => $rows, 'problems' => $problems, 'empty' => $parsed['empty'], 'records' => $parsed['records']];
    }

    /**
     * What the trial run has shown and the import must find again (R1-93): for each row the member and what the member has now, as far as
     * the file decides it. An address can belong to somebody else by then, who would get the kind that the board gave to the first one,
     * and what an admin decided by hand since then is not overwritten unseen.
     *
     * @param  array<int, array{email: string, kind: string, honorary: string, id: int}>  $rows
     * @param  array<int, ?User>  $members  by row number
     * @return list<array{int, int, ?string, ?bool}>
     */
    public static function plan(array $rows, array $members): array
    {
        $plan = [];
        foreach ($rows as $number => $values) {
            $plan[] = [$number, (int) $values['id'], $members[$number]?->membership_kind?->value, $values['honorary'] === self::KEEP ? null : (bool) $members[$number]?->honorary];
        }

        return $plan;
    }

    /** @param  array{email: string, kind: string, honorary: string, id: int}  $values */
    public static function differs(User $member, array $values): bool
    {
        return $member->membership_kind?->value !== $values['kind']
            || ($values['honorary'] !== self::KEEP && $member->honorary !== ($values['honorary'] === 'yes'));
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
        return new StrictCsv(self::PATH, self::SHOWN_PATH, self::COLUMNS, self::REQUIRED, self::ALIASES, self::HEADER_MESSAGE,
            'the columns this file may have', 'Nothing was changed.');
    }

    /**
     * @param  array<string, ?string>  $cells
     * @return array<string, mixed>|string the clean values, or the reason word
     */
    private static function check(array $cells): array|string
    {
        foreach ($cells as $value) {
            if ($value !== null && preg_match('/[\x00-\x1F\x7F]/', $value)) {
                return 'control character in a field';
            }
        }

        $hasHonorary = array_key_exists('honorary', $cells);
        $values = [
            'email' => $cells['email'],
            'kind' => isset($cells['kind']) ? Str::lower($cells['kind']) : null,
            'honorary' => isset($cells['honorary']) ? Str::lower($cells['honorary']) : null,
        ];

        $validator = Validator::make($values, [
            'email' => ['required', 'email:rfc', 'max:255', 'not_regex:/\.invalid$/i'],
            'kind' => ['required', 'in:ordinary,extraordinary'],
            'honorary' => ['nullable', 'in:yes,no'],
        ]);
        if ($validator->fails()) {
            $failed = $validator->failed();
            if (isset($failed['email'])) {
                return array_key_first($failed['email']) === 'Required' ? 'e-mail address missing' : 'e-mail address not valid';
            }
            if (isset($failed['kind'])) {
                return 'kind must be ordinary or extraordinary';
            }

            return 'honorary must be yes, no or empty';
        }
        if (! self::addressable((string) $values['email'])) {
            return 'e-mail address not valid';
        }

        return [
            'email' => Str::lower(trim((string) $values['email'])),
            'kind' => $values['kind'],
            'honorary' => $hasHonorary ? ($values['honorary'] ?? 'no') : self::KEEP,
        ];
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
