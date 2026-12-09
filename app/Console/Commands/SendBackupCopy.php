<?php

namespace App\Console\Commands;

use App\Backup\BackupCopy;
use App\Backup\OffsiteStorage;
use App\Backup\OffsiteStorageException;
use App\Models\SystemValue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Sends the newest encrypted backup copy to the off-site storage (R1-34). Runs every night and sends only when the
 * last successful send is 6 days 12 hours old or more, so a failed week is tried again the next night. After a
 * successful send, copies in the storage folder that are older than 30 days are deleted.
 *
 * Nothing secret is ever written out: every Throwable is caught here, the log gets a fixed word, a status number and
 * the class name, and the output gets a fixed sentence. Nothing is rethrown, because Laravel's handler would print the
 * address of a connection error.
 */
#[Signature('ern:send-backup-copy')]
#[Description('Send the newest encrypted backup copy to the off-site storage once a week and delete its copies older than 30 days there')]
class SendBackupCopy extends Command
{
    /** A week, less 12 hours, so the nightly run after a week never lands just short of it. */
    private const DUE_AFTER_HOURS = 6 * 24 + 12;

    /** The web scheduler address allows 600 seconds for all jobs of a minute: no clean-up after this. */
    private const CLEANUP_AFTER_SECONDS = 480;

    public function handle(): int
    {
        $started = microtime(true);
        $word = 'answer';
        $status = null;

        try {
            $config = fn (string $key) => trim((string) config('ern.backup_copy.'.$key));
            $values = array_map($config, ['public_key', 'dav_url', 'dav_user', 'dav_password']);
            if (! BackupCopy::anySetting()) {
                SystemValue::forget(SystemValue::BACKUP_COPY_SEND_PROBLEM, SystemValue::BACKUP_COPY_SEND_PROBLEM_AT);
                $this->info('The off-site storage is not set up. Nothing was sent.');

                return self::SUCCESS;
            }
            if (in_array('', $values, true)) {
                return $this->problem('not-set-up');
            }
            $storage = OffsiteStorage::from($values[1], $values[2], $values[3]);
            if ($storage === null) {
                return $this->problem('url');
            }

            $sent = SystemValue::time(SystemValue::BACKUP_COPY_SENT_AT);
            if ($sent !== null && $sent->greaterThan(now()->subHours(self::DUE_AFTER_HOURS))) {
                $this->info('The last copy was sent less than a week ago. Nothing to do.');

                return self::SUCCESS;
            }

            $copy = BackupCopy::newest();
            if ($copy === null || $copy->at->lessThan(now()->utc()->subHours(BackupCopy::FRESH_HOURS))) {
                return $this->problem('no-copy');
            }
            $path = Storage::disk('backups')->path($copy->name);
            $size = (int) filesize($path);

            $storage->put($copy->name, $path);

            // Check that it arrived complete, with the size we sent.
            $listing = $storage->listing();
            $arrived = array_filter($listing, fn ($e) => $e['name'] === $copy->name && ! $e['collection'] && $e['parent'] === $storage->folderPath() && $e['size'] === $size);
            if ($arrived === []) {
                try {
                    $storage->delete($copy->name);
                } catch (OffsiteStorageException) {
                    // The next send replaces it.
                }

                return $this->problem('incomplete');
            }

            SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, now()->utc()->toIso8601String());
            SystemValue::put(SystemValue::BACKUP_COPY_SENT_FILE, $copy->name);
            SystemValue::forget(SystemValue::BACKUP_COPY_SEND_PROBLEM, SystemValue::BACKUP_COPY_SEND_PROBLEM_AT);

            $deleted = $this->cleanUp($storage, $listing, $started);
            $this->info('Sent '.$copy->name.' to the off-site storage.'.($deleted === null ? ' Old copies there could not be deleted this time.' : ' Deleted '.$deleted.' old copy(ies) there.'));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if ($e instanceof OffsiteStorageException) {
                $word = $e->problem;
                $status = $e->status;
            }

            return $this->problem($word, $status, $e instanceof OffsiteStorageException ? ($e->cause ?? $e::class) : $e::class);
        }
    }

    /**
     * Deletes the storage's own copies that are older than 30 days. Returns how many were deleted, or null when the
     * clean-up did not finish (it never fails the send: the files stay for the next week).
     *
     * @param  list<array{name: string, parent: string, collection: bool, size: ?int}>  $listing
     */
    private function cleanUp(OffsiteStorage $storage, array $listing, float $started): ?int
    {
        $limit = now()->utc()->subDays(BackupCopy::KEEP_REMOTE_DAYS);
        $deleted = 0;
        try {
            foreach ($listing as $entry) {
                // Only our own copies, directly in the configured folder, with the exact name.
                if ($entry['collection'] || $entry['parent'] !== $storage->folderPath()
                    || ! preg_match(BackupCopy::NAME, $entry['name'], $m)
                    || ! (BackupCopy::time($m[1])?->lessThan($limit))) {
                    continue;
                }
                if (microtime(true) - $started > self::CLEANUP_AFTER_SECONDS) {
                    throw new OffsiteStorageException('answer');
                }
                // The address is built from the matched name, never from what the server called it.
                $storage->delete($entry['name']);
                $deleted++;
            }
            SystemValue::forget(SystemValue::BACKUP_COPY_CLEANUP_PROBLEM_AT);

            return $deleted;
        } catch (\Throwable $e) {
            Log::warning('Old encrypted backup copies could not be deleted at the storage.', ['status' => $e instanceof OffsiteStorageException ? $e->status : null, 'error' => $e::class]);
            SystemValue::put(SystemValue::BACKUP_COPY_CLEANUP_PROBLEM_AT, now()->utc()->toIso8601String());

            return null;
        }
    }

    /** Records the problem as a fixed word and prints the fixed sentence. Nothing else leaves here. */
    private function problem(string $word, ?int $status = null, ?string $error = null): int
    {
        $stored = $word === 'answer' && $status !== null ? 'answer-'.$status : $word;
        try {
            BackupCopy::recordSendProblem($stored);
        } catch (\Throwable $e) {
            Log::warning('The encrypted backup copy problem could not be recorded.', ['error' => $e::class]);
        }
        Log::warning('The encrypted backup copy could not be sent.', ['step' => $word, 'status' => $status, 'error' => $error]);
        $this->error(BackupCopy::sentence($stored, true));

        return self::FAILURE;
    }
}
