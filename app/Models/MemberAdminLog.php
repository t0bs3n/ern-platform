<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the members log (R1-15): a role given or removed, the list exported, or (R1-29) a member's
 * two-factor sign-in removed by an admin or reset from the server, (R1-31) a membership ended or an end request closed. Ids only: never a secret or a code.
 */
class MemberAdminLog extends Model
{
    public const ROLE_GIVEN = 'role_given';

    public const ROLE_REMOVED = 'role_removed';

    public const LIST_EXPORTED = 'list_exported';

    public const TWO_FACTOR_REMOVED = 'two_factor_removed';

    public const TWO_FACTOR_RESET = 'two_factor_reset';

    public const MEMBERSHIP_ENDED = 'membership_ended';

    public const END_REQUEST_CLOSED = 'end_request_closed';

    public const ATLAS_LINK_REMOVED = 'atlas_link_removed';

    // An application deleted without an e-mail (R1-72): the actor, no member, detail `application:<id>`.
    public const APPLICATION_DELETED = 'application_deleted';

    // After a restore (R1-32): the restored account was ended again from the list of ended memberships.
    public const MEMBERSHIP_ENDED_AGAIN = 'ended_again';

    // The first admin was created from the server (R1-38): no actor, the member is the new admin.
    public const ADMIN_CREATED = 'admin_created';

    // The import of the old member list and the invitation batches (R1-19): no actor, no member, detail `rows:N`.
    public const MEMBERS_IMPORTED = 'members_imported';

    public const INVITATIONS_SENT = 'invitations_sent';

    // The kind of membership (R8-01): set by an admin or by the approval; the honorary mark set or removed. Ids and words only.
    public const KIND_SET = 'kind_set';

    public const HONORARY_SET = 'honorary_set';

    public const HONORARY_REMOVED = 'honorary_removed';

    // The kinds set from the board's file on the live server (R8-02): no actor, no member, detail `rows:N`.
    public const KINDS_IMPORTED = 'kinds_imported';

    // Assembly invitations by post (R8-04): the switch turned on or off by the member (no actor) or by an admin. Ids only.
    public const BY_POST_ON = 'by_post_on';

    public const BY_POST_OFF = 'by_post_off';

    // A General Assembly prepared or canceled (R8-07): the actor, no member, detail `assembly:<id>`.
    public const ASSEMBLY_CREATED = 'assembly_created';

    public const ASSEMBLY_CANCELED = 'assembly_canceled';

    // An e-mail to all members (R8-06): finished (actor: who started it, detail `mailing:<id> sent:<n>`) or stopped by an admin (detail `mailing:<id>`). No subject, no address.
    public const MAILING_SENT = 'mailing_sent';

    public const MAILING_CANCELED = 'mailing_canceled';

    // The invitation of a General Assembly (R8-08): started (actor, detail `assembly:<id> mailing:<id>`) and finished sending (actor: who started it, detail `mailing:<id> sent:<n> post:<k>`). Ids and numbers only.
    public const ASSEMBLY_INVITED = 'assembly_invited';

    public const INVITATION_SENT = 'invitation_sent';

    // A General Assembly started and ended, and the attendance list changed by an admin (R8-10): the actor, for attendance also the member, detail `assembly:<id>`. Ids only.
    public const ASSEMBLY_OPENED = 'assembly_opened';

    public const ASSEMBLY_ENDED = 'assembly_ended';

    public const ATTENDANCE_ADDED = 'attendance_added';

    public const ATTENDANCE_REMOVED = 'attendance_removed';

    // A vote opened, closed or canceled at a General Assembly (R8-12): the actor, no member, detail `vote:<id>`. Ids only, never the wording or a name.
    public const VOTE_OPENED = 'vote_opened';

    public const VOTE_CLOSED = 'vote_closed';

    public const VOTE_CANCELED = 'vote_canceled';

    // A result confirmed and the acceptance of an elected candidate set or removed (R8-14): the actor, no member, details `vote:<id>` and `vote:<id> candidate:<id>`.
    public const VOTE_CONFIRMED = 'vote_confirmed';

    public const ACCEPTANCE_SET = 'acceptance_set';

    public const ACCEPTANCE_REMOVED = 'acceptance_removed';

    // The signed minutes of a General Assembly were uploaded or replaced (R8-15): the actor, detail `assembly:<id>`. Never the file name.
    public const MINUTES_UPLOADED = 'minutes_uploaded';

    // The board list was updated from a General Assembly (R8-20): the actor, no member, detail `assembly:<id>`. Never a name, a role or a count.
    public const BOARD_UPDATED = 'board_updated';

    // Lines older than this are deleted every day (R1-39, ern:delete-old-logs).
    public const KEEP_YEARS = 2;

    public const UPDATED_AT = null;

    protected $table = 'member_admin_log';

    protected $guarded = ['*'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public static function write(string $action, ?int $actor, ?int $member = null, ?string $role = null, ?string $detail = null): void
    {
        (new static)->forceFill([
            'action' => $action, 'actor_id' => $actor, 'member_id' => $member, 'role' => $role, 'detail' => $detail,
        ])->save();
    }
}
