<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the Database tab's log (R2-08): who did what, as ids and an action word. */
class DatabaseLog extends Model
{
    public const ADDED = 'added';

    public const EDITED = 'edited';

    public const HIDDEN = 'hidden';

    public const SHOWN = 'shown';

    public const LIST_CHANGED = 'list_changed';

    public const REPORT_CLOSED = 'report_closed';

    public const UPDATED_AT = null;

    protected $table = 'database_log';

    protected $guarded = ['*'];

    public static function write(string $action, ?int $actor, ?int $publication = null, ?int $candidate = null, ?string $detail = null): void
    {
        (new static)->forceFill([
            'action' => $action, 'actor_id' => $actor, 'publication_id' => $publication,
            'candidate_id' => $candidate, 'detail' => $detail === null ? null : mb_substr($detail, 0, 60),
        ])->save();
    }
}
