<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of the content log (R1-38): who saved or deleted which item. Ids and words only: never a title or text. */
class ContentLog extends Model
{
    public const KIND_PAGE = 'page';

    public const KIND_NEWS = 'news';

    public const KIND_PERSON = 'person';

    public const KIND_NOTICE = 'notice';

    public const KIND_EVENT = 'event';

    public const KIND_CONFERENCE = 'conference';

    public const KIND_SPONSOR = 'sponsor';

    public const KIND_ABSTRACT = 'abstract';

    public const CREATED = 'created';

    public const EDITED = 'edited';

    public const DELETED = 'deleted';

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    public const AGREEMENT = 'agreement';

    public const LINKED = 'linked';

    public const UNLINKED = 'unlinked';

    // Lines older than this are deleted every day (R1-39, ern:delete-old-logs).
    public const KEEP_YEARS = 2;

    public const UPDATED_AT = null;

    protected $table = 'content_log';

    protected $guarded = ['*'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function write(string $kind, string $action, ?int $actor, int $item): void
    {
        (new static)->forceFill([
            'kind' => $kind, 'action' => $action, 'actor_id' => $actor, 'item_id' => $item,
        ])->save();
    }
}
