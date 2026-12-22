<?php

namespace App\Members;

use App\Models\Assembly;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A member whose "End my membership" request was open when the invitation to an assembly went out got no e-mail (R8-39,
 * MailingRecipients). When the request is closed and the membership goes on, the member votes again, so the board has to
 * invite them by letter (statutes § 13 (4)). This writes them into the list "Invite in writing".
 */
final class MissedInvitations
{
    /**
     * The invitations that may still matter, locked. Call it inside the transaction and before the member's row is read: the
     * sending locks the same row for each e-mail, so it is either past this member or sees them as a member again.
     *
     * @return list<MemberMailing>
     */
    public static function lock(): array
    {
        $ids = Assembly::query()->whereIn('status', [Assembly::INVITED, Assembly::OPEN])->whereNotNull('invitation_mailing_id')->pluck('invitation_mailing_id');

        return MemberMailing::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->all();
    }

    /**
     * Lists the member for every invitation that went past them. In doubt (the request came while the e-mails were going
     * out) they are listed: a letter too many does no harm.
     *
     * @param  list<MemberMailing>  $mailings  from lock()
     * @return int how many invitations they were listed for
     */
    public static function record(User $member, CarbonInterface $requestedAt, array $mailings): int
    {
        $missed = 0;
        foreach ($mailings as $mailing) {
            $passed = $mailing->finished_at !== null
                ? $requestedAt->lessThanOrEqualTo($mailing->finished_at)
                : $mailing->cursor_user_id >= $member->id;
            // Joined after the invitation went out: the page lists them by that rule already.
            if (! $passed || ($mailing->finished_at !== null && $member->approved_at?->greaterThan($mailing->finished_at))) {
                continue;
            }
            // A row for another reason (by post, address not usable) stays: they are on the list with it.
            $missed += DB::table((new MemberMailingFailure)->getTable())->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id, 'reason' => MemberMailingFailure::MISSED]);
        }

        return $missed;
    }
}
