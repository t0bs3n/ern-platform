<?php

namespace App\Members;

use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;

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
            // The list holds the day of ending in the event time zone (R8-34), so it is read as the start of that day
            // in the same zone: a board term then ends on the same day as before the restore. Lines written before
            // R8-34 hold the UTC day and come out as they did before. The zone is fixed to Europe/Berlin (DECISIONS).
            // Converted to UTC: the framework writes a date as its wall-clock time, without converting the zone.
            $endedAt = $member->membership_ended_at
                ?? CarbonImmutable::parse($entries[$hash], (string) config('ern.event_timezone'))->startOfDay()->utc();
            ($this->anonymize)($member, $endedAt);
            if (! $wasEnded) {
                MemberAdminLog::write(MemberAdminLog::MEMBERSHIP_ENDED_AGAIN, null, $member->id);
                $again++;
            }
        }

        return $again;
    }
}
