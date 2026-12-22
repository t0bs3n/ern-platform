<?php

namespace App\Members;

use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The list of ended memberships (R1-32). It lives in a file outside the database, so a restore cannot remove it.
 * One line per ending: a keyed hash of the member id and the account's creation time, and the day of ending in the
 * event time zone (R8-34). Lines written before R8-34 hold the UTC day, which reads the same (see ReapplyEndedMemberships).
 * The format has no marker or version on purpose: the old code reads the new lines correctly, so a rollback stays safe.
 * The first line is a check value made with the same key, so a wrong key is noticed instead of lines being skipped.
 * Since R1-65 an ending adds one more line of the same form for the application the member came from.
 * The file is only ever appended to: it is never opened in a mode that cuts it short, and never deleted.
 */
class ErasureList
{
    private const HEADER = 'ern-ended-memberships v1 ';

    private const CHECK_TEXT = 'ern-ended-memberships-check';

    private const RECORD = '/^[0-9a-f]{64} \d{4}-\d{2}-\d{2}( withdrawn)?$/';

    public function path(): string
    {
        return (string) config('ern.erasure_list');
    }

    /** The key counts as set from 32 characters on. The upload makes 64. */
    private function key(): ?string
    {
        $key = (string) config('ern.erasure_key');

        return strlen($key) >= 32 ? $key : null;
    }

    /** A keyed hash of the member id and the account's creation time. Nothing in it names the person. */
    public function hash(User $member): ?string
    {
        $key = $this->key();
        if ($key === null) {
            return null;
        }
        $created = $member->created_at?->copy()->utc()->format('Y-m-d H:i:s') ?? '';

        return hash_hmac('sha256', 'member|'.$member->id.'|'.$created, $key);
    }

    /**
     * A keyed hash of an application: its id and the moment the applicant agreed (R1-65). Both stay on the decision after the approval.
     * The id alone is not enough: a database that started fresh gives it to someone else.
     */
    public function applicationHash(int $id, CarbonInterface $agreedAt): ?string
    {
        $key = $this->key();

        return $key === null ? null : hash_hmac('sha256', 'application|'.$id.'|'.$agreedAt->copy()->utc()->format('Y-m-d H:i:s'), $key);
    }

    private function checkLine(string $key): string
    {
        return self::HEADER.hash_hmac('sha256', self::CHECK_TEXT, $key);
    }

    /**
     * Stops with a plain sentence when the list cannot be used.
     *
     * @throws ErasureListException
     */
    public function assertUsable(bool $forWriting): void
    {
        $this->load();
        if ($forWriting && $this->key() === null) {
            throw new ErasureListException('The erasure key is missing. Upload the site again, then try once more.');
        }
    }

    /**
     * The hashes of all ended memberships, each with the day of ending in the event time zone (older lines: the UTC day). A missing or empty file means none.
     *
     * @return array<string, string>
     *
     * @throws ErasureListException
     */
    public function entries(): array
    {
        return $this->load();
    }

    /** @return array<string, string> */
    private function load(): array
    {
        $path = $this->path();
        $content = is_file($path) ? file_get_contents($path) : '';
        if ($content === false) {
            throw new ErasureListException('The list of ended memberships is damaged. Nothing was changed. Tell the person who maintains the platform.');
        }
        if ($content === '') {
            return [];
        }

        $lines = explode("\n", $content);
        // A last line without a line break was cut off by a failed write. That ending was rolled back (see
        // EndMembership), so the line is skipped. The next write ends it with a line break.
        $last = array_pop($lines);
        if ($last !== '' && ! preg_match(self::RECORD, $last) && ! $this->isCutOff($last)) {
            throw $this->damaged();
        }
        if ($lines === []) {
            throw $this->damaged();
        }
        $first = array_shift($lines);
        if (! preg_match('/^'.preg_quote(self::HEADER, '/').'[0-9a-f]{64}$/', $first)) {
            throw $this->damaged();
        }
        $key = $this->key();
        if ($key === null || ! hash_equals($this->checkLine($key), $first)) {
            throw new ErasureListException("The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.");
        }

        $entries = [];
        foreach ($lines as $line) {
            if (! preg_match(self::RECORD, $line)) {
                // A cut-off line that a later write ended with a line break. It never holds a real entry:
                // only anything that is not the start of a record at all makes the list damaged.
                if ($this->isCutOff($line)) {
                    continue;
                }
                throw $this->damaged();
            }
            [$hash, $date] = explode(' ', $line);
            if (str_ends_with($line, ' withdrawn')) {
                unset($entries[$hash]);
            } else {
                $entries[$hash] = $date;
            }
        }

        return $entries;
    }

    /** Whether the line is the beginning of a record, as a write that failed part-way leaves it. */
    private function isCutOff(string $line): bool
    {
        if (preg_match('/^[0-9a-f]{0,63}$/', $line)) {
            return true;
        }
        if (preg_match('/^[0-9a-f]{64}( (\d{0,4}|\d{4}-\d{0,2}|\d{4}-\d{2}-\d{0,2}))?$/', $line)) {
            return true;
        }
        if (preg_match('/^[0-9a-f]{64} \d{4}-\d{2}-\d{2} (.*)$/', $line, $m)) {
            return str_starts_with('withdrawn', $m[1]);
        }

        return false;
    }

    private function damaged(): ErasureListException
    {
        return new ErasureListException('The list of ended memberships is damaged. Nothing was changed. Tell the person who maintains the platform.');
    }

    /** @param  list<string>  $applications  the hashes of the applications this member came from */
    public function append(User $member, CarbonInterface $at, array $applications = []): void
    {
        $this->write($member, $at, '', $applications);
    }

    /**
     * Cancels an ending whose database change did not happen. Withdrawing a line that does not exist removes nothing.
     *
     * @param  list<string>  $applications
     */
    public function withdraw(User $member, CarbonInterface $at, array $applications = []): void
    {
        $this->write($member, $at, ' withdrawn', $applications);
    }

    /** @param  list<string>  $applications */
    private function write(User $member, CarbonInterface $at, string $suffix, array $applications): void
    {
        $failed = new ErasureListException('The list of ended memberships could not be written. Nothing was changed.');
        $key = $this->key();
        $hash = $this->hash($member);
        if ($key === null || $hash === null) {
            throw new ErasureListException('The erasure key is missing. Upload the site again, then try once more.');
        }
        $day = $at->copy()->setTimezone((string) config('ern.event_timezone'))->format('Y-m-d');
        // The member's line last: a write that fails part-way never leaves it without the others.
        $line = implode('', array_map(fn (string $one) => $one.' '.$day.$suffix."\n", [...$applications, $hash]));

        $old = umask(0077);
        try {
            $dir = dirname($this->path());
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw $failed;
            }
            // 'a+': reads, and every write goes to the end. Never a mode that truncates.
            $handle = @fopen($this->path(), 'a+');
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
                if ($size === 0) {
                    $out = $this->checkLine($key)."\n".$line;
                } else {
                    // Under the lock: the key must still match the list before anything is added.
                    rewind($handle);
                    $first = fgets($handle);
                    if ($first === false || ! hash_equals($this->checkLine($key)."\n", $first)) {
                        throw new ErasureListException("The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.");
                    }
                    // A write that failed part-way leaves a line without its line break: end it first.
                    fseek($handle, -1, SEEK_END);
                    $out = (fread($handle, 1) === "\n" ? '' : "\n").$line;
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
}
