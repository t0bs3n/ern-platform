<?php

namespace App\Members;

use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An admin sets the kind of membership and the honorary mark of a member (R8-01). One transaction: the member
 * row is locked, an ended or unapproved member answers 404 and nothing changes, and a log line is written only
 * for what changed. The log holds ids and words only.
 */
final class SetMembershipKind
{
    public function __invoke(User $admin, User $member, ?MembershipKind $kind, bool $honorary): void
    {
        DB::transaction(function () use ($admin, $member, $kind, $honorary) {
            $locked = User::whereKey($member->id)->lockForUpdate()->first();
            abort_unless($locked !== null && $locked->isApproved(), 404);

            $kindChanged = $locked->membership_kind !== $kind;
            $honoraryChanged = (bool) $locked->honorary !== $honorary;

            if (! $kindChanged && ! $honoraryChanged) {
                return;
            }

            $locked->forceFill(['membership_kind' => $kind, 'honorary' => $honorary])->save();

            if ($kindChanged) {
                MemberAdminLog::write(MemberAdminLog::KIND_SET, $admin->id, $locked->id, null, $kind?->value ?? 'not set');
            }
            if ($honoraryChanged) {
                MemberAdminLog::write($honorary ? MemberAdminLog::HONORARY_SET : MemberAdminLog::HONORARY_REMOVED, $admin->id, $locked->id);
            }
        });
    }
}
