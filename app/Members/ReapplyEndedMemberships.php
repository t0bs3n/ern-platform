<?php

namespace App\Members;

use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\Carbon;

/**
 * After a restore (R1-32): every restored member on the list of ended memberships is anonymized again.
 * Returns how many members were not yet ended in the restored database. Writes numbers and ids to the log only.
 */
final class ReapplyEndedMemberships
{
    public function __construct(private readonly ErasureList $list, private readonly AnonymizeMember $anonymize) {}

    /** @param  array<string, string>  $entries  hash => date, from ErasureList::entries() */
    public function __invoke(array $entries): int
    {
        if ($entries === []) {
            return 0;
        }

        $again = 0;
        foreach (User::query()->select(['id', 'created_at', 'membership_ended_at'])->lazyById() as $row) {
            $hash = $this->list->hash($row);
            if ($hash === null || ! isset($entries[$hash])) {
                continue;
            }
            $member = User::query()->find($row->id);
            if ($member === null) {
                continue;
            }
            $wasEnded = $member->membership_ended_at !== null;
            ($this->anonymize)($member, $member->membership_ended_at ?? Carbon::parse($entries[$hash], 'UTC')->startOfDay());
            if (! $wasEnded) {
                MemberAdminLog::write(MemberAdminLog::MEMBERSHIP_ENDED_AGAIN, null, $member->id);
                $again++;
            }
        }

        return $again;
    }
}
