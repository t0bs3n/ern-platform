<?php

namespace App\Console\Commands;

use App\Backup\SqlDumper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Saves the whole database into private storage (R0-12): storage/app/backups/db-<date>.sql.gz.
 * Runs every night. Backups older than 30 days are deleted, also because they hold personal data.
 */
#[Signature('ern:backup-database {--no-prune : Keep old backups (used by the restore for its safety copy)}')]
#[Description('Save the database into private storage and delete backups older than 30 days')]
class BackupDatabase extends Command
{
    public const KEEP_DAYS = 30;

    public function handle(): int
    {
        $disk = Storage::disk('backups');
        $name = 'db-'.now()->utc()->format('Y-m-d-His').'.sql.gz';
        $disk->makeDirectory('');
        $path = $disk->path($name);

        // Only the owner may read a backup, from its first byte on: it holds personal data.
        $umask = umask(0077);
        try {
            $out = gzopen($path.'.part', 'wb6');
            try {
                app(SqlDumper::class)->dump($out);
            } finally {
                // gzclose writes the last block: if the disk is full, this is where it fails.
                $closed = gzclose($out);
            }
            if (! $closed) {
                throw new \RuntimeException('The backup file could not be finished.');
            }
            // Read it back once: only a complete file becomes a backup.
            $in = gzopen($path.'.part', 'rb');
            try {
                app(SqlDumper::class)->verify($in);
            } finally {
                gzclose($in);
            }
            rename($path.'.part', $path);
        } catch (\Throwable $e) {
            // A half-written file would hold personal data that the 30-day clean-up never finds.
            if (is_file($path.'.part')) {
                unlink($path.'.part');
            }
            throw $e;
        } finally {
            umask($umask);
        }

        $deleted = $this->option('no-prune') ? 0 : $this->prune();
        $this->info('Saved '.$name.' ('.number_format((int) filesize($path) / 1024, 0).' KB). Deleted '.$deleted.' old backup(s).');

        return self::SUCCESS;
    }

    private function prune(): int
    {
        $disk = Storage::disk('backups');
        $limit = now()->utc()->subDays(self::KEEP_DAYS);
        $deleted = 0;

        foreach ($disk->files() as $file) {
            if (preg_match('/^db-(\d{4}-\d{2}-\d{2}-\d{6})\.sql\.gz$/', $file, $m)
                && Carbon::createFromFormat('Y-m-d-His', $m[1], 'UTC')->lessThan($limit)) {
                $disk->delete($file);
                $deleted++;
            }
            // A half-written file left by a backup that was killed (time or memory limit) holds
            // personal data too. After a day it is certainly no longer being written.
            if (preg_match('/^db-(\d{4}-\d{2}-\d{2}-\d{6})\.sql\.gz\.part$/', $file, $m)
                && Carbon::createFromFormat('Y-m-d-His', $m[1], 'UTC')->lessThan(now()->utc()->subDay())) {
                $disk->delete($file);
            }
        }

        return $deleted;
    }
}
