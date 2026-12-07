<?php

namespace App\Backup;

use App\Console\Commands\BackupDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * When the newest complete backup was made (R1-39). Read from the file names on the disk, not from
 * the database: a restore replaces the database but not the backups folder. A half-written `.part`
 * file is no backup.
 */
class NewestBackup
{
    public function at(): ?CarbonImmutable
    {
        $newest = null;
        foreach (Storage::disk('backups')->files() as $file) {
            if (preg_match(BackupDatabase::FILE_PATTERN, $file, $m)) {
                $time = CarbonImmutable::createFromFormat('Y-m-d-His', $m[1], 'UTC');
                if ($time !== false && $time->format('Y-m-d-His') === $m[1] && ($newest === null || $time->greaterThan($newest))) {
                    $newest = $time;
                }
            }
        }

        return $newest;
    }

    /** No backup at all, or one older than 26 hours. Exactly 26 hours is still fine. */
    public function isOverdue(?CarbonImmutable $at = null, bool $known = false): bool
    {
        // Callers that already read the newest time pass it, so the folder is listed once.
        $at = $known ? $at : $this->at();

        return $at === null || $at->lessThan(now()->utc()->subHours(BackupDatabase::WARN_AFTER_HOURS));
    }
}
