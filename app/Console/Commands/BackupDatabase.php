<?php

namespace App\Console\Commands;

use App\Backup\BackupCopy;
use App\Backup\BeforeRestore;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Mail\BackupFailed;
use App\Members\MemberSwitches;
use App\Models\User;
use App\Teaching\WithdrawalRecord;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * Saves the whole database into private storage (R0-12): storage/app/backups/db-<date>.sql.gz.
 * Runs every night, and before every upload changes the database (R1-62, scripts/server.sh). Backups older than 30 days are deleted, also
 * because they hold personal data.
 */
#[Signature('ern:backup-database {--no-prune : Keep old backups (used by the restore and by every upload)} {--unsure : The database may be half filled (used by a restore on a site that was down or has no member)} {--skip-empty : Save nothing when the database has no tables yet (the first upload)}')]
#[Description('Save the database into private storage and delete backups older than 30 days')]
class BackupDatabase extends Command
{
    public const KEEP_DAYS = 30;

    /** A complete backup file: db-<UTC date and time>.sql.gz (never the half-written .part). */
    public const FILE_PATTERN = '/^db-(\d{4}-\d{2}-\d{2}-\d{6})\.sql\.gz$/';

    /**
     * A copy of a database that may be half filled: saved while a restore had not finished, or by a restore on a site that was down
     * (R1-65) or has not a single member (R1-92).
     * Its own name keeps it out of everything that looks for a backup: "latest", the System page, the off-site copy, the restore by name.
     */
    public const UNSURE_PATTERN = '/^unsure-(\d{4}-\d{2}-\d{2}-\d{6})\.sql\.gz$/';

    /** How many seconds in a row may be taken before a backup gives up. */
    private const NAME_TRIES = 10;

    /** The System page warns when the newest backup is older than this (R1-39). */
    public const WARN_AFTER_HOURS = 26;

    /** The answer of --skip-empty. scripts/server.sh looks for exactly this sentence. */
    public const NOTHING_TO_SAVE = 'The database has no tables yet. Nothing to save.';

    /**
     * Fixed words for the failure e-mail: the step that failed, never an error text (R1-39).
     *
     * @var array<string, string>
     */
    public const STEPS = [
        'folder' => 'preparing the backup folder',
        'write' => 'writing the backup file',
        'finish' => 'finishing the backup file',
        'check' => 'checking the backup file',
        'keep' => 'keeping the backup file',
        'prune' => 'deleting backups older than 30 days',
    ];

    public function handle(): int
    {
        $disk = Storage::disk('backups');
        $unsure = $this->option('unsure') || app(UnfinishedRestore::class)->exists();
        $step = 'folder';
        $part = null;
        $umask = null;

        try {
            if ($this->option('skip-empty') && app(SqlDumper::class)->isEmpty()) {
                $this->info(self::NOTHING_TO_SAVE);

                return self::SUCCESS;
            }
            $disk->makeDirectory('');
            // Only the owner may read a backup, from its first byte on: it holds personal data.
            $umask = umask(0077);
            $step = 'write';
            [$name, $part] = $this->reserveName($unsure ? 'unsure-' : 'db-');
            $path = $disk->path($name);
            $this->stopForRestore($unsure);
            $out = gzopen($part, 'wb6');
            try {
                app(SqlDumper::class)->dump($out);
                $step = 'finish';
            } finally {
                // gzclose writes the last block: if the disk is full, this is where it fails.
                $closed = gzclose($out);
            }
            if (! $closed) {
                throw new \RuntimeException('The backup file could not be finished.');
            }
            // Read it back once: only a complete file becomes a backup.
            $step = 'check';
            $in = gzopen($part, 'rb');
            try {
                app(SqlDumper::class)->verify($in);
            } finally {
                gzclose($in);
            }
            $this->stopForRestore($unsure);
            $step = 'keep';
            rename($part, $path);
            $part = null;

            $step = 'prune';
            $deleted = $this->option('no-prune') ? 0 : $this->prune();
            if (! $this->option('no-prune')) {
                // The month files of withdrawn permissions (R3-32). A failure here never fails the backup.
                try {
                    app(WithdrawalRecord::class)->prune();
                } catch (\Throwable $e) {
                    Log::warning('The record of withdrawn permissions could not be cleaned up.', ['error' => $e::class]);
                }
                // The lists of switches (R1-63) that a restore left behind. A failure here never fails the backup.
                try {
                    if (! app(UnfinishedRestore::class)->exists()) {
                        app(MemberSwitches::class)->deleteOld();
                    }
                } catch (\Throwable $e) {
                    Log::warning('The list of switches of a restore could not be deleted.', ['error' => $e::class]);
                }
                try {
                    if (! app(UnfinishedRestore::class)->exists()) {
                        app(BeforeRestore::class)->deleteOld();
                    }
                } catch (\Throwable $e) {
                    Log::warning('The counters and roles of a restore could not be deleted.', ['error' => $e::class]);
                }
                // The encrypted copy for the off-site storage (R1-34). It never fails the plain backup, and never
                // for the restore's safety copy (--no-prune): that one only has to be restorable here.
                if (! $unsure) {
                    BackupCopy::makeQuietly($name);
                }
            }
        } catch (\Throwable $e) {
            // A half-written file would hold personal data that the 30-day clean-up never finds. $part is set only while the file is ours.
            if ($part !== null && is_file($part)) {
                unlink($part);
            }
            // The admins hear about it. The exception is thrown again: the restore (R1-32) knows
            // that its safety copy failed only by this exception, so it must never become an exit code.
            $this->alertAdmins($step);
            throw $e;
        } finally {
            if ($umask !== null) {
                umask($umask);
            }
        }

        $this->info('Saved '.$name.' ('.number_format((int) filesize($path) / 1024, 0).' KB). Deleted '.$deleted.' old backup(s).');

        return self::SUCCESS;
    }

    /**
     * A restore can have emptied the database since the start of this run (R1-93), while it waited for its name or while it read the
     * tables. Such a file must not become the newest backup.
     */
    private function stopForRestore(bool $unsure): void
    {
        if (! $unsure && app(UnfinishedRestore::class)->exists()) {
            throw new \RuntimeException('A restore started while this backup was made.');
        }
    }

    /**
     * Reserves the name of this second, or of the next free one (R1-93). Two backups can start within one second, most importantly the
     * safety copy of a restore: under the same name it would replace the backup that is being restored. The half-written file is the
     * reservation, and it has the same name for both kinds ("db-" and "unsure-"), so they never share a second (R1-94). It is created only if it does not exist, and the finished names are looked at after that: whoever renames a file to
     * its finished name had the reservation until then. A second is also taken when a finished file of the other kind ("db-" or "unsure-")
     * has it, because docs/DEPLOY.md tells how to rename one to the other. A later second is waited for: a restore compares the time in
     * the name with what members did, so a name must never be ahead of the reading.
     *
     * @return array{string, string} the name of the finished file, and the path of the half-written one
     */
    private function reserveName(string $prefix): array
    {
        $disk = Storage::disk('backups');
        $second = now()->utc()->toImmutable();
        for ($try = 0; $try < self::NAME_TRIES; $try++, $second = $second->addSecond()) {
            $stamp = $second->format('Y-m-d-His').'.sql.gz';
            $part = $disk->path('db-'.$stamp.'.part');
            $reserved = @fopen($part, 'x');
            if ($reserved === false) {
                if (! is_writable(dirname($part))) {
                    throw new \RuntimeException('The backup file could not be created.');
                }

                continue;
            }
            fclose($reserved);
            clearstatcache();
            // The last one only comes from an earlier version, whose run can still go on during an upload.
            $taken = array_filter(['db-'.$stamp, 'unsure-'.$stamp, 'unsure-'.$stamp.'.part'], fn (string $file) => file_exists($disk->path($file)));
            if ($taken === []) {
                if ($try > 0) {
                    Sleep::until($second);
                }

                return [$prefix.$stamp, $part];
            }
            unlink($part);
        }

        throw new \RuntimeException('There is no free name for the backup file.');
    }

    /** A fixed e-mail to every admin (R1-39). It never hides the failure itself: errors here are logged with ids only. */
    private function alertAdmins(string $step): void
    {
        try {
            $admins = User::approvedAdmins()->get();
        } catch (\Throwable $e) {
            Log::warning('The backup failure alert could not be sent.', ['error' => $e::class]);

            return;
        }

        $mail = fn () => new BackupFailed(self::STEPS[$step] ?? self::STEPS['write'], now()->toImmutable());
        foreach ($admins as $admin) {
            try {
                Mail::to($admin->email)->send($mail());
            } catch (\Throwable $e) {
                Log::warning('A backup failure alert could not be sent.', ['recipient' => $admin->id, 'error' => $e::class]);
            }
        }
    }

    private function prune(): int
    {
        $disk = Storage::disk('backups');
        $limit = now()->utc()->subDays(self::KEEP_DAYS);
        $deleted = 0;

        foreach ($disk->files() as $file) {
            if ((preg_match(self::FILE_PATTERN, $file, $m) || preg_match(self::UNSURE_PATTERN, $file, $m))
                && Carbon::createFromFormat('Y-m-d-His', $m[1], 'UTC')->lessThan($limit)) {
                $disk->delete($file);
                $deleted++;
            }
            // A half-written file left by a backup that was killed (time or memory limit) holds
            // personal data too. After a day it is certainly no longer being written.
            if (preg_match('/^(?:db|unsure)-(\d{4}-\d{2}-\d{2}-\d{6})\.sql\.gz\.part$/', $file, $m)
                && Carbon::createFromFormat('Y-m-d-His', $m[1], 'UTC')->lessThan(now()->utc()->subDay())) {
                $disk->delete($file);
            }
        }

        return $deleted;
    }
}
