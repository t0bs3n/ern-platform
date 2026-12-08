<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Small values the platform keeps about itself, such as the time of the last scheduled run.
 */
#[Fillable(['key', 'value'])]
class SystemValue extends Model
{
    public const LAST_SCHEDULED_RUN = 'last_scheduled_run';

    // The last restore (R1-32): when, from which file, and how many ended memberships were applied again.
    public const LAST_RESTORE_AT = 'last_restore_at';

    public const LAST_RESTORE_FILE = 'last_restore_file';

    public const LAST_RESTORE_REAPPLIED = 'last_restore_reapplied';

    // The old member list was imported (R1-19): the date. The import runs once.
    public const MEMBERS_IMPORTED_AT = 'members_imported_at';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public static function put(string $key, string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function time(string $key): ?CarbonImmutable
    {
        $value = static::query()->find($key)?->value;

        return $value === null ? null : CarbonImmutable::parse($value);
    }
}
