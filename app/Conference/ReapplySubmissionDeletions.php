<?php

namespace App\Conference;

use App\Models\ContentLog;
use App\Models\Submission;
use App\Teaching\ReapplyWithdrawals;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the submissions again that an admin deleted on request (R5-13) and the drafts that their authors deleted (R5-39)
 * after the backup (R5-19). The backup has the older state, so such a submission would be back after the restore, with the
 * text of an author who asked for it to go.
 *
 * A line counts when it lies at or after the backup time minus the margin of the other records. Every submission (id and
 * creation time) is one transaction with the row locked. A row that is missing, or whose creation time differs from the line
 * (a database that started fresh and reuses ids), is left alone. The row goes through `SubmissionDeleter::remove()`: reviews
 * and decisions go by the cascade, an abstract made from it stays. No status check: a draft line has the same form. It writes
 * no new record line, sends no e-mail and leaves the counter of numbers alone. The log line holds the id only, no actor.
 */
final class ReapplySubmissionDeletions
{
    /**
     * @param  list<array{time: int, id: int, created: int}>  $entries  in record order
     * @return int how many submissions were deleted again
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): int
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(ReapplyWithdrawals::MARGIN_MINUTES)->getTimestamp();

        $groups = [];
        foreach ($entries as $entry) {
            if ($entry['time'] >= $from) {
                $groups[$entry['id'].'-'.$entry['created']] = ['id' => $entry['id'], 'created' => $entry['created']];
            }
        }

        $deleted = 0;
        foreach ($groups as $group) {
            $deleted += DB::transaction(function () use ($group): int {
                $row = Submission::query()->whereKey($group['id'])->lockForUpdate()->first();
                if ($row === null || (int) $row->created_at?->getTimestamp() !== $group['created']) {
                    return 0;
                }
                SubmissionDeleter::remove($row);
                ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DELETED, null, $row->id);

                return 1;
            });
        }

        return $deleted;
    }
}
