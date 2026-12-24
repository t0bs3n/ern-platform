<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of the Database tab's log (R2-08): who did what, as ids and an action word. */
class DatabaseLog extends Model
{
    public const ADDED = 'added';

    public const EDITED = 'edited';

    public const HIDDEN = 'hidden';

    public const SHOWN = 'shown';

    public const LIST_CHANGED = 'list_changed';

    public const REPORT_CLOSED = 'report_closed';

    // The queue of found articles (R2-17).
    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const UNDONE = 'undone';

    public const DUPLICATE = 'duplicate';

    // Merging duplicates (R2-20): the detail holds "into entry <id>".
    public const MERGED = 'merged';

    // The import of the earlier database (R2-06): the detail holds the number of entries created.
    public const IMPORTED = 'imported';

    // Completing entries that were there already (R2-27, the import): the detail holds the number of entries.
    public const COMPLETED = 'completed';

    // Abstracts loaded by DOI (R2-27): the detail holds the number of abstracts found.
    public const ABSTRACTS_LOADED = 'abstracts_loaded';

    // The review list (R9-12). An undo is `undone` with one of these words as the detail.
    public const REVIEWED = 'reviewed';

    public const REVIEW_OUT = 'review_out';

    public const REVIEW_UNCLEAR = 'review_unclear';

    // The import of the literature database (R9-09): the detail holds the part and the counts.
    public const LITERATURE_IMPORTED = 'literature_imported';

    // People of the atlas (R9-13): the detail holds ids and a count, never a name.
    public const PERSON_OBJECTED = 'person_objected';

    public const PERSON_SHOWN = 'person_shown';

    public const PERSON_UNLINKED = 'person_unlinked';

    public const PERSON_DELETED = 'person_deleted';

    // Lines older than this are deleted every day (R1-39, ern:delete-old-logs).
    public const KEEP_YEARS = 2;

    public const UPDATED_AT = null;

    protected $table = 'database_log';

    protected $guarded = ['*'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    public static function write(string $action, ?int $actor, ?int $publication = null, ?int $candidate = null, ?string $detail = null): void
    {
        (new static)->forceFill([
            'action' => $action, 'actor_id' => $actor, 'publication_id' => $publication,
            'candidate_id' => $candidate, 'detail' => $detail === null ? null : mb_substr($detail, 0, 60),
        ])->save();
    }
}
