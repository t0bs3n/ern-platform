<?php

namespace App\Members;

use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The list of ended memberships (R1-32). It lives in a file outside the database, so a restore cannot remove it.
 * One line per ending: a keyed hash of the member id and the account's creation time, and the UTC date.
 * The first line is a check value made with the same key, so a wrong key is noticed instead of lines being skipped.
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
     * The hashes of all ended memberships, each with the date of ending. A missing or empty file means none.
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
            throw new ErasureListException('The list of ended memberships is damaged. Nothing was changed. Tell Claude.');
        }
        if ($content === '') {
            return [];
        }

        $lines = explode("\n", $content);
        // A file that does not end with a line break was cut off in the middle of a line.
        if (array_pop($lines) !== '' || $lines === []) {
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

    private function damaged(): ErasureListException
    {
        return new ErasureListException('The list of ended memberships is damaged. Nothing was changed. Tell Claude.');
    }

    public function append(User $member, CarbonInterface $at): void
    {
        $this->write($member, $at, '');
    }

    /** Cancels an ending whose database change did not happen. Withdrawing a line that does not exist removes nothing. */
    public function withdraw(User $member, CarbonInterface $at): void
    {
        $this->write($member, $at, ' withdrawn');
    }

    private function write(User $member, CarbonInterface $at, string $suffix): void
    {
        $failed = new ErasureListException('The list of ended memberships could not be written. Nothing was changed.');
        $key = $this->key();
        $hash = $this->hash($member);
        if ($key === null || $hash === null) {
            throw new ErasureListException('The erasure key is missing. Upload the site again, then try once more.');
        }
        $line = $hash.' '.$at->copy()->utc()->format('Y-m-d').$suffix."\n";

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
                    $out = $line;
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
