<?php

namespace App\Conference;

use App\Models\Conference;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the reference numbers moving forward over a restore (R5-19, decided by Tobi on 20 December 2026). A submission made after
 * the backup is lost, but its author already holds its number. So the restore reads the counter of every conference before it
 * replaces the database (`snapshot()`) and afterwards never lets the restored counter be lower (`apply()`). A number is never
 * given twice; a gap in the numbers is fine. A conference is matched by id and creation time (a database that started fresh
 * reuses ids). Numbers only, nothing else is kept.
 */
final class SubmissionNumberFloor
{
    /** @return array<int, array{created: int, next: int}> conference id => creation time and next number */
    public static function snapshot(): array
    {
        // After a failed restore the database can be empty: restoring the safety copy must still work.
        if (! Schema::hasTable('conferences') || ! Schema::hasColumn('conferences', 'submissions_next_number')) {
            return [];
        }
        $found = [];
        foreach (Conference::query()->get(['id', 'created_at', 'submissions_next_number']) as $row) {
            $found[(int) $row->id] = ['created' => (int) $row->created_at?->getTimestamp(), 'next' => (int) $row->submissions_next_number];
        }

        return $found;
    }

    /**
     * @param  array<int, array{created: int, next: int}>  $before
     * @return int how many counters were raised
     */
    public static function apply(array $before): int
    {
        $raised = 0;
        foreach ($before as $id => $was) {
            $row = Conference::query()->whereKey($id)->first();
            if ($row === null || (int) $row->created_at?->getTimestamp() !== $was['created']) {
                continue;
            }
            $raised += Conference::query()->whereKey($id)->where('submissions_next_number', '<', $was['next'])->toBase()
                ->update(['submissions_next_number' => $was['next']]);
        }

        return $raised;
    }
}
