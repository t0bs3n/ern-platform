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

    public const KIND_PROGRAM = 'program';

    // An author claim on an abstract (R4-35): the decision of the conference team. Ids only.
    public const KIND_ABSTRACT_CLAIM = 'abstract_claim';

    // A submission (R5-08 on): reviewers asked and removed. Ids only.
    public const KIND_SUBMISSION = 'submission';

    // A press source (R6-02). Ids only: never a name or an address.
    public const KIND_PRESS_SOURCE = 'press_source';

    // A press headline (R6-04): shown, left out or taken down by an editor. Ids only: never a title or a link.
    public const KIND_PRESS = 'press';

    public const CREATED = 'created';

    public const EDITED = 'edited';

    public const DELETED = 'deleted';

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    // An editor left a press headline out (R6-04).
    public const LEFT_OUT = 'left_out';

    public const AGREEMENT = 'agreement';

    // Written by the restore only (R4-37), without an actor: a withdrawn agreement or a hide that the restore applied again.
    public const AGREEMENT_AGAIN = 'agreement_again';

    public const HIDDEN_AGAIN = 'hidden_again';

    // Rooms of the program (R4-11). Sessions use created, edited and deleted.
    public const ROOM_ADDED = 'room_added';

    public const ROOM_EDITED = 'room_edited';

    public const ROOM_REMOVED = 'room_removed';

    // Talks and items of the program (R4-12): the item is the slot id.
    public const SLOT_ADDED = 'slot_added';

    public const SLOT_EDITED = 'slot_edited';

    public const SLOT_REMOVED = 'slot_removed';

    public const CONFIRMED = 'confirmed';

    public const REFUSED = 'refused';

    public const ASSIGNED = 'assigned';

    public const UNASSIGNED = 'unassigned';

    // A reviewer saved a review, or handed an assignment back (R5-09). Ids only: never a recommendation or a word of a review.
    public const REVIEWED = 'reviewed';

    public const CONFLICT = 'conflict';

    // The final editor's decision (R5-10). Ids only: never a result or a word of the feedback.
    public const DECIDED = 'decided';

    public const DECISION_REMOVED = 'decision_removed';

    public const EDITOR_CONFLICT = 'editor_conflict';

    public const EDITOR_CLEARED = 'editor_cleared';

    // A decision was sent to the author (R5-11). Ids only: the submission, and the person who pressed the button.
    public const SENT = 'sent';

    // The conference team changed the corresponding author's name or address, or made a new private link (R5-13). Ids only.
    public const CONTACT_CHANGED = 'contact_changed';

    public const LINK_RENEWED = 'link_renewed';

    // An abstract draft was made from a submission (R5-14). Ids only.
    public const COPIED = 'copied';

    // The accepted submissions were downloaded as a file (R5-15). The item is the conference.
    public const EXPORTED = 'exported';

    public const LINKED = 'linked';

    // The abstracts of a conference were imported from a file (R4-08), no actor. The item is the conference.
    public const IMPORTED = 'imported';

    public const UNLINKED = 'unlinked';

    // A count of submissions the daily rule deleted, no actor (R5-18).
    public const DELETED_BY_RULE = 'deleted_by_rule';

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
