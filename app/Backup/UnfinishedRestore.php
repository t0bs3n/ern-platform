<?php

namespace App\Backup;

use App\Console\Commands\BackupDatabase;
use RuntimeException;

/**
 * The mark of a restore that has begun to replace the database and has not finished (R1-62). It lies outside the database, in
 * shared/storage/app/restore-unfinished.txt. While it is there, nothing may end the maintenance page: not a second restore that stops
 * early, not an upload and not "Going back" (scripts/server.sh tests for the same file). Only a restore that succeeds removes it.
 * Line 1 is the name of the first safety copy, or "unknown". No personal data.
 */
class UnfinishedRestore
{
    private const UNKNOWN = 'unknown';

    public function exists(): bool
    {
        clearstatcache(true, $this->path());

        return is_file($this->path());
    }

    /**
     * Before the database is emptied. A mark that is there already stays as it is: it names the copy of the last good state. An
     * empty name means that the last good state is not known. The file appears complete or not at all.
     */
    public function begin(?string $safetyCopy): void
    {
        if ($this->exists()) {
            return;
        }
        $path = $this->path();
        $old = umask(0077);
        try {
            $written = @file_put_contents($path.'.new', ($safetyCopy ?? self::UNKNOWN)."\nA restore has not finished. Do not delete this file. See docs/DEPLOY.md, \"Backups\".\n");
            if ($written === false || ! @rename($path.'.new', $path)) {
                throw new RuntimeException('The mark of an unfinished restore could not be written.');
            }
        } finally {
            umask($old);
        }
    }

    /** The backup that brings the last good state back, or null when there is no mark or its first line is not a backup's name. */
    public function safetyCopy(): ?string
    {
        if (! $this->exists()) {
            return null;
        }
        $first = trim(strtok((string) @file_get_contents($this->path()), "\n") ?: '');

        return preg_match(BackupDatabase::FILE_PATTERN, $first) ? $first : null;
    }

    /** The restore is complete. If the file cannot be deleted, the restore has failed: the site stays closed. */
    public function finish(): void
    {
        if ($this->exists() && ! @unlink($this->path())) {
            throw new RuntimeException('The mark of an unfinished restore could not be deleted.');
        }
    }

    private function path(): string
    {
        return (string) config('ern.restore_mark');
    }
}
