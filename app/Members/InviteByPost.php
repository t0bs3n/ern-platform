<?php

namespace App\Members;

use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sets the switch "Send assembly invitations by post, not by e-mail" for one member (R8-04, statutes § 13 (4)).
 * Used by the member's own profile (no actor) and by the admin page (the admin is the actor). One transaction:
 * the member row is locked, an ended or unapproved member answers 404 and nothing changes. The time is stored only
 * when the switch goes from off to on, so it stays the first moment of the express exclusion, and it is emptied
 * when the switch goes off. A log line (ids and words only) is written only when the switch changed.
 */
final class InviteByPost
{
    public function __invoke(?User $actor, User $member, bool $on): void
    {
        DB::transaction(function () use ($actor, $member, $on) {
            $locked = User::whereKey($member->id)->lockForUpdate()->first();
            abort_unless($locked !== null && $locked->isApproved(), 404);

            if ((bool) $locked->invite_by_post === $on) {
                return;
            }

            $locked->forceFill(['invite_by_post' => $on, 'invite_by_post_at' => $on ? now() : null])->save();
            MemberAdminLog::write($on ? MemberAdminLog::BY_POST_ON : MemberAdminLog::BY_POST_OFF, $actor?->id, $locked->id);
        });

        $member->refresh();
    }
}
