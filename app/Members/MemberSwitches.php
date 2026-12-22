<?php

namespace App\Members;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The switches with which members hide themselves, kept through a restore (R1-63): the photo on About Us, the entry in the directory and
 * the Discord name in it. What was off before the restore is off after it. Nothing is ever switched on.
 *
 * While the restore runs, the list also lies outside the database (shared/storage/app/restore-switches.txt), because a second restore after
 * a failed one starts from a half-filled database. It counts only together with the mark of an unfinished restore (UnfinishedRestore).
 * One line per member who has something off: the id, the creation time, the words of the switches. No name and no address.
 */
class MemberSwitches
{
    /** The word in the file and its column. */
    private const COLUMNS = ['photo' => 'show_photo_on_about', 'directory' => 'listed_in_directory', 'discord' => 'show_discord_in_directory'];

    private const HEAD = 'ern-restore-switches v1';

    private const END = 'end';

    /**
     * Every member with something off, from the database as it is now. A table or column that does not exist yet has nothing to hide.
     *
     * @return array<string, list<string>> "<id> <creation time>" => words
     */
    public function snapshot(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }
        $columns = array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn('users', $column));
        if ($columns === []) {
            return [];
        }
        $off = [];
        foreach (DB::table('users')->select(['id', 'created_at', ...array_values($columns)])->orderBy('id')->cursor() as $row) {
            $words = array_keys(array_filter($columns, fn (string $column) => ! $row->{$column}));
            if ($words !== []) {
                $off[self::key($row)] = $words;
            }
        }

        return $off;
    }

    /** @param array<string, list<string>> $off */
    public function write(array $off): void
    {
        $lines = [self::HEAD];
        foreach ($off as $key => $words) {
            $lines[] = $key.' '.implode(',', $words);
        }
        $lines[] = self::END;
        $path = $this->path();
        $old = umask(0077);
        try {
            $text = implode("\n", $lines)."\n";
            if (@file_put_contents($path.'.new', $text) !== strlen($text) || ! @rename($path.'.new', $path)) {
                throw new RuntimeException('The switches of the members could not be written.');
            }
        } finally {
            umask($old);
        }
    }

    /** @return array<string, list<string>>|null null when there is no file. A damaged one throws. */
    public function read(): ?array
    {
        clearstatcache(true, $this->path());
        if (! is_file($this->path())) {
            return null;
        }
        $lines = explode("\n", rtrim((string) @file_get_contents($this->path()), "\n"));
        if (array_shift($lines) !== self::HEAD || array_pop($lines) !== self::END) {
            throw new RuntimeException('The switches of the members could not be read.');
        }
        $off = [];
        foreach ($lines as $line) {
            if (! preg_match('/^(\d+ \d+) ((?:photo|directory|discord)(?:,(?:photo|directory|discord))*)$/', $line, $m)) {
                throw new RuntimeException('The switches of the members could not be read.');
            }
            $off[$m[1]] = explode(',', $m[2]);
        }

        return $off;
    }

    /**
     * Both lists together: off in one of them is off.
     *
     * @param  array<string, list<string>>  $one
     * @param  array<string, list<string>>  $other
     * @return array<string, list<string>>
     */
    public function merge(array $one, array $other): array
    {
        foreach ($other as $key => $words) {
            $one[$key] = array_values(array_unique([...$one[$key] ?? [], ...$words]));
        }

        return $one;
    }

    /**
     * Switches off what the list names and what is on. Only a row whose id and creation time both match: a member made after the backup
     * is gone, and the id may belong to someone else.
     *
     * @param  array<string, list<string>>  $off
     * @return int the number of members changed
     */
    public function apply(array $off): int
    {
        return DB::transaction(function () use ($off): int {
            $changed = 0;
            $rows = DB::table('users')->select(['id', 'created_at', ...array_values(self::COLUMNS)])->orderBy('id')->get();
            foreach ($rows as $row) {
                $values = [];
                foreach ($off[self::key($row)] ?? [] as $word) {
                    if ($row->{self::COLUMNS[$word]}) {
                        $values[self::COLUMNS[$word]] = false;
                    }
                }
                if ($values !== []) {
                    DB::table('users')->where('id', $row->id)->update($values);
                    $changed++;
                }
            }

            return $changed;
        });
    }

    public function delete(): void
    {
        clearstatcache(true, $this->path());
        if (is_file($this->path()) && ! @unlink($this->path())) {
            throw new RuntimeException('The list of the switches could not be deleted.');
        }
    }

    /** A list that a killed restore left before it changed anything. The caller has checked that no restore is unfinished. */
    public function deleteOlderThanADay(): void
    {
        clearstatcache(true, $this->path());
        if (is_file($this->path()) && (int) filemtime($this->path()) < now()->subDay()->getTimestamp()) {
            $this->delete();
        }
    }

    private static function key(object $row): string
    {
        return $row->id.' '.($row->created_at === null ? 0 : CarbonImmutable::parse($row->created_at, 'UTC')->getTimestamp());
    }

    private function path(): string
    {
        return (string) config('ern.restore_switches');
    }
}
