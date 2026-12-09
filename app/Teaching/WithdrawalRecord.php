<?php

namespace App\Teaching;

use App\Console\Commands\BackupDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The record of withdrawn permissions (R3-32). It lives in files outside the database, so a restore cannot remove it.
 * One file per UTC month, `withdrawals-YYYY-MM.txt`, one line per row and per permission taken away:
 *   <unix seconds> <unit|proposal> <id> <created_at of the row, unix seconds> <rec|share|adapt> <speaker|team>
 * The creation time guards against a database that started fresh (ids reused). Nothing else is in a line: no name,
 * address, title, text, token, file path or member id. With the database an id still points to a speaker, so the lines
 * count as pseudonymous data and are deleted with their month file (see prune()). Lines are only ever added, after the
 * withdrawal was committed, and never cut short.
 */
class WithdrawalRecord
{
    /** The backups are kept 30 days. 15 more days cover the safety copies and the weekly off-site copy (R1-34). */
    public const KEEP_DAYS = BackupDatabase::KEEP_DAYS + 15;

    public const PERMISSIONS = ['rec', 'share', 'adapt'];

    /** The word in a line for each permission column of the unit. */
    public const WORDS = [
        'permission_recording' => 'rec',
        'permission_slides_share' => 'share',
        'permission_slides_adapt' => 'adapt',
    ];

    private const FILE = '/^withdrawals-(\d{4})-(\d{2})\.txt$/';

    private const RECORD = '/^(\d{1,12}) (unit|proposal) (\d{1,10}) (\d{1,12}) (rec|share|adapt) (speaker|team)$/';

    public function folder(): string
    {
        return (string) config('ern.withdrawal_folder');
    }

    /**
     * Adds the lines after a committed withdrawal. A failure never blocks the withdrawal: it is reported with the
     * exception class only, and the caller goes on.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: string, 4: string}>  $items  kind, id, created_at (unix seconds), permission, by
     */
    public static function appendSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->append($items);
        } catch (\Throwable $e) {
            Log::warning('A withdrawn permission could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: string, 1: int, 2: int, 3: string, 4: string}>  $items
     *
     * @throws WithdrawalRecordException
     */
    public function append(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of withdrawn permissions could not be written.');
        $time = CarbonImmutable::now('UTC');
        $out = '';
        foreach ($items as [$kind, $id, $created, $permission, $by]) {
            $line = $time->getTimestamp().' '.$kind.' '.$id.' '.$created.' '.$permission.' '.$by;
            if (preg_match(self::RECORD, $line) !== 1) {
                throw $failed;
            }
            $out .= $line."\n";
        }
        $path = $this->folder().'/withdrawals-'.$time->format('Y-m').'.txt';

        $old = umask(0077);
        try {
            $dir = $this->folder();
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw $failed;
            }
            // 'a+': reads, and every write goes to the end. Never a mode that truncates.
            $handle = @fopen($path, 'a+');
            if ($handle === false) {
                throw $failed;
            }
            try {
                if (! flock($handle, LOCK_EX)) {
                    throw $failed;
                }
                $size = fstat($handle)['size'] ?? null;
                if ($size === null) {
                    throw $failed;
                }
                if ($size > 0) {
                    // A write that failed part-way leaves a line without its line break: end it first.
                    fseek($handle, -1, SEEK_END);
                    $out = (fread($handle, 1) === "\n" ? '' : "\n").$out;
                }
                $written = fwrite($handle, $out);
                if ($written !== strlen($out) || ! fflush($handle)) {
                    throw $failed;
                }
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        } finally {
            umask($old);
        }
    }

    /**
     * @return list<string> the full paths of the month files, oldest first
     *
     * @throws WithdrawalRecordException
     */
    private function files(): array
    {
        $dir = $this->folder();
        if (! is_dir($dir)) {
            return [];
        }
        $files = [];
        // @: an unreadable folder must not raise an error whose text holds the server path.
        $names = @scandir($dir);
        if ($names === false) {
            throw $this->unreadable();
        }
        foreach ($names as $name) {
            if (preg_match(self::FILE, $name) === 1 && is_file($dir.'/'.$name)) {
                $files[] = $dir.'/'.$name;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * All lines of all month files. A missing folder or an empty file means none.
     *
     * @return list<array{time: int, kind: string, id: int, created: int, permission: string, by: string}>
     *
     * @throws WithdrawalRecordException
     */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->files() as $path) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw $this->unreadable();
            }
            if ($content === '') {
                continue;
            }
            $lines = explode("\n", $content);
            // A last line without a line break was cut off by a failed write. It is skipped (it never said all it
            // meant to say). The next write ends it with a line break.
            $last = array_pop($lines);
            if ($last !== '') {
                if (preg_match(self::RECORD, $last) === 1) {
                    $lines[] = $last;
                } elseif (! $this->isCutOff($last)) {
                    throw $this->damaged();
                }
            }
            foreach ($lines as $line) {
                if (preg_match(self::RECORD, $line, $m) !== 1) {
                    // A cut-off line that a later write ended with a line break.
                    if ($this->isCutOff($line)) {
                        continue;
                    }
                    throw $this->damaged();
                }
                $entries[] = ['time' => (int) $m[1], 'kind' => $m[2], 'id' => (int) $m[3], 'created' => (int) $m[4], 'permission' => $m[5], 'by' => $m[6]];
            }
        }

        return $entries;
    }

    /** Whether the line is the beginning of a record, as a write that failed part-way leaves it. */
    private function isCutOff(string $line): bool
    {
        $whole = ['/^\d{1,12}$/', ['unit', 'proposal'], '/^\d{1,10}$/', '/^\d{1,12}$/', self::PERMISSIONS, ['speaker', 'team']];
        $start = ['/^\d{0,12}$/', ['unit', 'proposal'], '/^\d{0,10}$/', '/^\d{0,12}$/', self::PERMISSIONS, ['speaker', 'team']];
        $parts = explode(' ', $line);
        if (count($parts) > 6) {
            return false;
        }
        foreach ($parts as $i => $part) {
            $isLast = $i === count($parts) - 1;
            $shape = $isLast ? $start[$i] : $whole[$i];
            if (is_string($shape)) {
                if (preg_match($shape, $part) !== 1) {
                    return false;
                }
            } elseif ($isLast) {
                if (! collect($shape)->contains(fn (string $word) => str_starts_with($word, $part))) {
                    return false;
                }
            } elseif (! in_array($part, $shape, true)) {
                return false;
            }
        }

        return true;
    }

    private function unreadable(): WithdrawalRecordException
    {
        return new WithdrawalRecordException('The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.');
    }

    private function damaged(): WithdrawalRecordException
    {
        return new WithdrawalRecordException('The list of withdrawn permissions is damaged. Nothing was changed. Tell the person who maintains the platform.');
    }

    /**
     * Deletes the month files whose month ended more than KEEP_DAYS ago, and nothing else in the folder. A whole file
     * goes at once: nothing is ever rewritten.
     *
     * @return int the number of files deleted
     */
    public function prune(): int
    {
        $limit = CarbonImmutable::now('UTC')->subDays(self::KEEP_DAYS);
        $deleted = 0;
        foreach ($this->files() as $path) {
            if (preg_match(self::FILE, basename($path), $m) !== 1) {
                continue;
            }
            $monthEnd = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC')->addMonth();
            if ($monthEnd->lessThan($limit) && @unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
