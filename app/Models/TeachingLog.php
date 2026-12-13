<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * One line of the Teaching tab's log (R3-01): who did what, as ids and an action word. Never a title
 * and never free text from a person. R3-01 itself writes no line.
 */
class TeachingLog extends Model
{
    public const UNIT_CREATED = 'unit_created';

    public const DRAFT_SAVED = 'draft_saved';

    public const PUBLISHED = 'published';

    public const OFFLINE = 'offline';

    public const PERMISSIONS = 'permissions';

    public const UNIT_DELETED = 'unit_deleted';

    public const PROPOSED = 'proposed';

    public const ADDED = 'added';

    public const REVISED = 'revised';

    public const WITHDRAWN = 'withdrawn';

    public const STEP = 'step';

    public const OUTCOME = 'outcome';

    public const REOPENED = 'reopened';

    public const OWNER = 'owner';

    public const FEEDBACK = 'feedback';

    public const NOTES = 'notes';

    public const LINK_RENEWED = 'link_renewed';

    public const CONTACT_CHANGED = 'contact_changed';

    public const DATE = 'date';

    public const SERIES_CHANGED = 'series_changed';

    public const PROGRAM_PUBLISHED = 'program_published';

    public const MATERIALS_SENT = 'materials_sent';

    public const MATERIALS_ACCEPTED = 'materials_accepted';

    public const PROPOSAL_DELETED = 'proposal_deleted';

    public const DELETED_BY_RULE = 'deleted_by_rule';

    public const PAPER_NOTICE = 'paper_notice';

    public const PERMISSIONS_AGAIN = 'permissions_again';

    public const ABSTRACT_LINKED = 'abstract_linked';

    /** The action words of docs/DATA_MODEL.md, each at most 20 characters. */
    public const ACTIONS = [
        self::UNIT_CREATED,
        self::DRAFT_SAVED,
        self::PUBLISHED,
        self::OFFLINE,
        self::PERMISSIONS,
        self::UNIT_DELETED,
        self::PROPOSED,
        self::ADDED,
        self::REVISED,
        self::WITHDRAWN,
        self::STEP,
        self::OUTCOME,
        self::REOPENED,
        self::OWNER,
        self::FEEDBACK,
        self::NOTES,
        self::LINK_RENEWED,
        self::CONTACT_CHANGED,
        self::DATE,
        self::SERIES_CHANGED,
        self::PROGRAM_PUBLISHED,
        self::MATERIALS_SENT,
        self::MATERIALS_ACCEPTED,
        self::PROPOSAL_DELETED,
        self::DELETED_BY_RULE,
        self::PAPER_NOTICE,
        self::PERMISSIONS_AGAIN,
        self::ABSTRACT_LINKED,
    ];

    // Lines older than this are deleted every day (R1-39, ern:delete-old-logs).
    public const KEEP_YEARS = 2;

    public const UPDATED_AT = null;

    protected $table = 'teaching_log';

    protected $guarded = ['*'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function write(string $action, ?int $actor, ?int $unit = null, ?int $proposal = null, ?string $detail = null): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('Unknown teaching log action.');
        }

        (new static)->forceFill([
            'action' => $action, 'actor_id' => $actor, 'teaching_unit_id' => $unit,
            'lecture_proposal_id' => $proposal, 'detail' => $detail === null ? null : mb_substr($detail, 0, 60),
        ])->save();
    }
}
