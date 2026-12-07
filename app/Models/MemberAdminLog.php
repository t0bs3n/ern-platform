<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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

    // After a restore (R1-32): the restored account was ended again from the list of ended memberships.
    public const MEMBERSHIP_ENDED_AGAIN = 'ended_again';

    // The first admin was created from the server (R1-38): no actor, the member is the new admin.
    public const ADMIN_CREATED = 'admin_created';

    public const UPDATED_AT = null;

    protected $table = 'member_admin_log';

    protected $guarded = ['*'];

    public static function write(string $action, ?int $actor, ?int $member = null, ?string $role = null, ?string $detail = null): void
    {
        (new static)->forceFill([
            'action' => $action, 'actor_id' => $actor, 'member_id' => $member, 'role' => $role, 'detail' => $detail,
        ])->save();
    }
}
