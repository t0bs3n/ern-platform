<?php

namespace App\Press;

use App\Models\ContentLog;
use App\Models\PressItem;
use App\Teaching\ReapplyWithdrawals;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Takes the press headlines down again that an editor took down after the backup (R6-10, following R5-19). The backup has the older
 * state, so a headline that was taken down (for example because it is about a real person) would be shown to members again.
 *
 * A line counts when it lies at or after the backup time minus the margin of the other records. Every headline (id and `found_at`) is
 * one transaction with the row locked. A row that is missing, or whose `found_at` differs from the line, is left alone. A shown or
 * waiting headline becomes `left_out`, `decided_by` empty, `decided_at` the time of the line (the 30 days of ern:delete-old-press count
 * from it). A headline already left out keeps its date. It never shows anything, writes no new record line and sends no e-mail. The log
 * line holds the id only, no actor.
 */
final class ReapplyPressTakeDowns
{
    /**
     * @param  list<array{time: int, id: int, found: int}>  $entries  in record order
     * @return int how many headlines were taken down again
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): int
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(ReapplyWithdrawals::MARGIN_MINUTES)->getTimestamp();

        $groups = [];
        foreach ($entries as $entry) {
            if ($entry['time'] >= $from) {
                $key = $entry['id'].'-'.$entry['found'];
                $groups[$key] = ['id' => $entry['id'], 'found' => $entry['found'], 'time' => max($entry['time'], $groups[$key]['time'] ?? 0)];
            }
        }

        $done = 0;
        foreach ($groups as $group) {
            $done += DB::transaction(function () use ($group): int {
                $row = PressItem::query()->whereKey($group['id'])->lockForUpdate()->first();
                if ($row === null || (int) $row->found_at?->getTimestamp() !== $group['found']
                    || ! in_array($row->status, [PressItem::SHOWN, PressItem::WAITING], true)) {
                    return 0;
                }
                $row->forceFill([
                    'status' => PressItem::LEFT_OUT,
                    'decided_by' => null,
                    'decided_at' => CarbonImmutable::createFromTimestampUTC($group['time']),
                ])->save();
                ContentLog::write(ContentLog::KIND_PRESS, ContentLog::HIDDEN, null, $row->id);

                return 1;
            });
        }

        return $done;
    }
}
