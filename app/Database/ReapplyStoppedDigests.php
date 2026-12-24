<?php

namespace App\Database;

use App\Models\SavedSearch;
use App\Models\SystemValue;
use App\Models\User;
use App\Teaching\ReapplyWithdrawals;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Switches the saved-search e-mails off again that a member stopped after the backup (R6-10, following R5-19). The backup has the
 * older state, so a member who said stop would get e-mails again. Two kinds of record line (R6-06, R6-07): one search, or every
 * search of one member (the stop link).
 *
 * A line counts when it lies at or after the backup time minus the margin of the other records. Every search or member (id and
 * creation time) is one transaction with the row locked. A row that is missing, or whose creation time differs from the line (a
 * database that started fresh and reuses ids), is left alone. It only ever switches e-mails off: never on, never a change between
 * week and month. It writes no new record line, sends no e-mail and logs nothing. The account's status is not looked at: an ended
 * membership is handled by ReapplyEndedMemberships, which deletes the searches.
 */
final class ReapplyStoppedDigests
{
    /**
     * @param  list<array{time: int, kind: 'search'|'member', id: int, created: int}>  $entries  in record order
     * @return array{searches: int, members: int}
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): array
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(ReapplyWithdrawals::MARGIN_MINUTES)->getTimestamp();

        $groups = ['search' => [], 'member' => []];
        foreach ($entries as $entry) {
            if ($entry['time'] >= $from) {
                $groups[$entry['kind']][$entry['id'].'-'.$entry['created']] = ['id' => $entry['id'], 'created' => $entry['created']];
            }
        }

        $searches = 0;
        foreach ($groups['search'] as $group) {
            $searches += DB::transaction(function () use ($group): int {
                $row = SavedSearch::query()->whereKey($group['id'])->lockForUpdate()->first();
                if ($row === null || (int) $row->created_at?->getTimestamp() !== $group['created'] || ! $row->emailsOn()) {
                    return 0;
                }
                DB::table('saved_searches')->where('id', $row->id)
                    ->update(['email_frequency' => SavedSearch::NONE, 'digest_checked_at' => null]);

                return 1;
            });
        }

        $members = 0;
        foreach ($groups['member'] as $group) {
            $members += DB::transaction(function () use ($group): int {
                // The member row first: the lock order of SavedSearches.
                $user = User::query()->whereKey($group['id'])->lockForUpdate()->first();
                if ($user === null || (int) $user->created_at?->getTimestamp() !== $group['created']) {
                    return 0;
                }
                $changed = DB::table('saved_searches')->where('user_id', $user->id)
                    ->whereIn('email_frequency', [SavedSearch::WEEK, SavedSearch::MONTH])
                    ->update(['email_frequency' => SavedSearch::NONE, 'digest_checked_at' => null]);

                return $changed > 0 ? 1 : 0;
            });
        }

        return ['searches' => $searches, 'members' => $members];
    }

    /**
     * After the restore: every search with e-mails on counts "new" from now, so no entry is mailed twice on the markers of the backup, and
     * the three values of a digest run that was interrupted are not kept (a refusal counter of the backup would skip the wrong member).
     *
     * @return int how many searches were set
     */
    public static function restartAfterRestore(): int
    {
        $count = DB::table('saved_searches')->whereIn('email_frequency', [SavedSearch::WEEK, SavedSearch::MONTH])
            ->update(['digest_checked_at' => now()]);
        SystemValue::forget(SystemValue::DIGESTS_PAUSED_AT, SystemValue::DIGESTS_REFUSED_USER, SystemValue::DIGESTS_REFUSED_RUNS, SystemValue::DIGESTS_LAST_SKIPPED);

        return $count;
    }
}
