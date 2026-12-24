<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Finds a form that was loaded before somebody else saved the same thing (R4-40). The form carries a hash of the stored values it
 * showed; the save compares it with the row as it is now, read under the lock. After a refused save the form keeps the old hash
 * together with the typed text, so a second press is refused too: only a page that was opened again can save.
 */
final class SeenStamp
{
    public const FIELD = 'seen';

    public const STALE = 'Somebody else changed this in the meantime. Nothing was saved. Copy what you typed, then reload the page.';

    /**
     * @param  list<string>  $columns  The columns that the form shows and saves.
     * @param  array<mixed>  $more  Values of the form that stand in other tables (R9-05). Without them the mark is the same as ever.
     */
    public static function of(Model $row, array $columns, array $more = []): string
    {
        $values = array_map(function (string $column) use ($row): ?string {
            $value = $row->getRawOriginal($column);

            return $value === null ? null : (string) $value;
        }, $columns);

        return hash('sha256', serialize($more === [] ? $values : [$values, $more]));
    }

    /** The value for the hidden field: the one of the refused form, or the row as it is now. */
    public static function field(Model $row, array $columns, array $more = []): string
    {
        $old = old(self::FIELD);

        return is_string($old) ? $old : self::of($row, $columns, $more);
    }

    /**
     * True when the form shows other values than the row holds. A form without the field was loaded before the platform had it
     * and is not refused, unless `$required` says so.
     *
     * @param  Model  $row  Read under the lock and not changed yet.
     * @param  list<string>  $columns
     */
    public static function isOld(Request $request, Model $row, array $columns, bool $required = false, array $more = []): bool
    {
        $sent = $request->input(self::FIELD);
        if ($sent === null) {
            return $required;
        }

        return ! is_string($sent) || ! hash_equals(self::of($row, $columns, $more), $sent);
    }

    /**
     * The same for a form whose save does not read the row again (R1-78): locks the row, then compares. Call it first in the
     * transaction. A row that is gone answers "not found".
     *
     * @param  list<string>  $columns
     *
     * @throws ValidationException
     */
    public static function checkStored(Request $request, Model $row, array $columns): void
    {
        self::check($request, $row->newQuery()->whereKey($row->getKey())->lockForUpdate()->firstOrFail(), $columns);
    }

    /**
     * @param  list<string>  $columns
     *
     * @throws ValidationException
     */
    public static function check(Request $request, Model $row, array $columns, array $more = []): void
    {
        if (self::isOld($request, $row, $columns, more: $more)) {
            throw ValidationException::withMessages([self::FIELD => self::STALE]);
        }
    }
}
