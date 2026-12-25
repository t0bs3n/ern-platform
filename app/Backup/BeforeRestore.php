<?php

namespace App\Backup;

use App\Conference\SubmissionNumberFloor;
use App\Members\PrivilegedRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * What a restore compares with the state before it: the next submission number of each conference (R5-19) and who held a role that can
 * change rights (R1-32). While a restore runs, both also lie outside the database (shared/storage/app/restore-before.txt), because a
 * second restore after a failed one starts from a half-filled database (R1-65). The file counts only together with the mark of an
 * unfinished restore (UnfinishedRestore). Ids, times, numbers and role words only: no name and no address.
 */
class BeforeRestore
{
    private const VERSION = 1;

    /**
     * Called while the maintenance page is up, after the safety copy.
     *
     * @return array{known: bool, numbers: array<int, array{created: int, next: int}>, roles: array<int, string>}
     *
     * @throws BeforeRestoreException when the list of the first run cannot be read
     */
    public function collect(bool $marked, bool $closed): array
    {
        $numbers = SubmissionNumberFloor::snapshot();
        if (! $marked) {
            // Without tables, or over a site that was down for an unknown reason, nobody knows what is missing.
            return ['known' => ! $closed && Schema::hasTable('conferences') && Schema::hasTable('user_roles')
                // On a new server the upload has made the tables, but nobody was ever here (R1-86).
                && DB::table('users')->exists(), 'numbers' => $numbers, 'roles' => PrivilegedRoles::snapshot()];
        }
        $before = $this->read();
        if ($before === null) {
            // Not the roles of a half-filled database: then every member with such a role is listed on the System page.
            return ['known' => false, 'numbers' => $numbers, 'roles' => []];
        }
        // The higher number counts: a gap is fine, a number given twice is not.
        foreach ($numbers as $id => $row) {
            $was = $before['numbers'][$id] ?? null;
            if ($was === null || ($was['created'] === $row['created'] && $row['next'] > $was['next'])) {
                $before['numbers'][$id] = $row;
            }
        }

        return $before;
    }

    /** @param array{known: bool, numbers: array<int, array{created: int, next: int}>, roles: array<int, string>} $before */
    public function write(array $before): void
    {
        $path = $this->path();
        $text = json_encode(['version' => self::VERSION] + $before, JSON_THROW_ON_ERROR)."\n";
        $old = umask(0077);
        try {
            if (@file_put_contents($path.'.new', $text) !== strlen($text) || ! @rename($path.'.new', $path)) {
                @unlink($path.'.new');
                throw new RuntimeException('The counters and roles of before the restore could not be written.');
            }
        } finally {
            umask($old);
        }
    }

    public function delete(): void
    {
        $this->remove($this->path());
    }

    /** What a restore left behind, for the nightly run. The caller has checked that no restore is unfinished. */
    public function deleteOld(): void
    {
        foreach ([$this->path(), $this->path().'.new'] as $path) {
            clearstatcache(true, $path);
            if (is_file($path) && (int) filemtime($path) < now()->subDay()->getTimestamp()) {
                $this->remove($path);
            }
        }
    }

    /** @return array{known: bool, numbers: array<int, array{created: int, next: int}>, roles: array<int, string>}|null null when there is no file */
    private function read(): ?array
    {
        clearstatcache(true, $this->path());
        if (! is_file($this->path())) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($this->path()), true);
        $good = is_array($data) && ($data['version'] ?? null) === self::VERSION && is_bool($data['known'] ?? null)
            && is_array($data['numbers'] ?? null) && is_array($data['roles'] ?? null);
        foreach ($good ? $data['numbers'] : [] as $id => $row) {
            $good = $good && is_int($id) && is_array($row) && is_int($row['created'] ?? null) && is_int($row['next'] ?? null);
        }
        foreach ($good ? $data['roles'] : [] as $id => $roles) {
            $good = $good && is_int($id) && is_string($roles);
        }
        if (! $good) {
            throw new BeforeRestoreException('The list '.basename($this->path()).', with the number counters and roles of before the restore, could not be read. See docs/DEPLOY.md, "If a restore fails".');
        }

        return ['known' => $data['known'], 'numbers' => $data['numbers'], 'roles' => $data['roles']];
    }

    private function remove(string $path): void
    {
        clearstatcache(true, $path);
        if (is_file($path) && ! @unlink($path)) {
            throw new RuntimeException('The counters and roles of before the restore could not be deleted.');
        }
    }

    private function path(): string
    {
        return (string) config('ern.restore_before');
    }
}
