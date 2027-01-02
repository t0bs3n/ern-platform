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

    // The encrypted backup copy (R1-34). Times are ISO times, problems are fixed words (the sentences live in
    // App\Backup\BackupCopy). Never an address, a user, a password or an error text.
    public const BACKUP_COPY_SENT_AT = 'backup_copy_sent_at';

    public const BACKUP_COPY_SENT_FILE = 'backup_copy_sent_file';

    public const BACKUP_COPY_SEND_PROBLEM = 'backup_copy_send_problem';

    public const BACKUP_COPY_SEND_PROBLEM_AT = 'backup_copy_send_problem_at';

    public const BACKUP_COPY_SEAL_PROBLEM = 'backup_copy_seal_problem';

    public const BACKUP_COPY_SEAL_PROBLEM_AT = 'backup_copy_seal_problem_at';

    public const BACKUP_COPY_CLEANUP_PROBLEM_AT = 'backup_copy_cleanup_problem_at';

    // The saved-search e-mails (R6-08). When the mail server first refused one (an ISO time, kept until one e-mail goes out again), and
    // the member whose e-mail it refused with an SMTP 5xx answer and in how many runs in a row. Numbers and times only.
    public const DIGESTS_PAUSED_AT = 'digests_paused_at';

    public const DIGESTS_REFUSED_USER = 'digests_refused_user';

    public const DIGESTS_REFUSED_RUNS = 'digests_refused_runs';

    /** The member who was skipped last because of refusals, until the next e-mail goes out (R6-22). */
    public const DIGESTS_LAST_SKIPPED = 'digests_last_skipped';

    /** The last refused try while one member after the other is refused (R6-22). */
    public const DIGESTS_TRIED_AT = 'digests_tried_at';

    /** The decisions to the authors (R1-86): the mail server did not confirm the last one, and until when the sending waits. */
    public const DECISIONS_UNCONFIRMED_AT = 'decisions_unconfirmed_at';

    public const DECISIONS_WAIT_UNTIL = 'decisions_wait_until';

    /** The example data on staging (R1-96): per group the ids of what the button made, with commas. Never on live (ern:check-launch). */
    public const EXAMPLE_CONFERENCE = 'example.conference';

    public const EXAMPLE_UNITS = 'example.units';

    public const EXAMPLE_EVENTS = 'example.events';

    public const EXAMPLE_MEMBERS = 'example.members';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public static function put(string $key, string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function forget(string ...$keys): void
    {
        static::query()->whereIn('key', $keys)->delete();
    }

    public static function time(string $key): ?CarbonImmutable
    {
        $value = static::query()->find($key)?->value;

        return $value === null ? null : CarbonImmutable::parse($value);
    }
}
