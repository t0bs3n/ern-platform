<?php

namespace App\Members;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The switches with which members hide themselves, kept through a restore (R1-63): the photo on About Us, the entry in the directory and
 * the Discord name in it. What was off before the restore is off after it. Nothing is ever switched on. The link to the atlas (R9-25) is
 * kept in the same way: a link comes back only if it is the one the member had before the restore.
 *
 * While the restore runs, the list also lies outside the database (shared/storage/app/restore-switches.txt), because a second restore after
 * a failed one starts from a half-filled database. It counts only together with the mark of an unfinished restore (UnfinishedRestore).
 * One line per member who has something off: the id, the creation time, the words of the switches. No name and no address.
 *
 * A second file beside it (…-kept.txt) holds the lines of members who are missing in the restored backup: if a newer backup is restored
 * next, they are back, and what they had off is off. It counts with and without the mark, and goes after 31 days: no backup is older.
 */
class MemberSwitches
{
    /** The word in the file and its column. */
    private const COLUMNS = ['photo' => 'show_photo_on_about', 'directory' => 'listed_in_directory', 'discord' => 'show_discord_in_directory'];

    /** The word for "no link to the atlas". With a link it is "atlas-<person>-<creation time of the person>": only this one may stay. */
    private const ATLAS = 'atlas';

    private const HEAD = 'ern-restore-switches v1';

    /** The members and their switches of before are there. */
    public const KNOWN = 'known';

    /** The site was down for an unknown reason, for example a stopped upload: the list is probably complete, but nobody can be sure. */
    public const UNSURE = 'unsure';

    /** The members of before or the list are gone: then everything is hidden (hideAll, R1-75). */
    public const LOST = 'lost';

    /** The first line of the file for each. */
    private const HEADS = [self::KNOWN => self::HEAD, self::UNSURE => self::HEAD.' not-known', self::LOST => self::HEAD.' lost'];

    private const END = 'end';

    private const WORD = 'photo|directory|discord|atlas(?:-\d+-\d+)?';

    private const KEEP_DAYS = 31;

    /**
     * What has to be off after this restore, and how sure that is. Called while the maintenance page is up. With the mark
     * the database is half filled, so the list of the first run counts. If something opened the site in between ($closed is false),
     * members may have changed a switch, so the database counts too, and the result is written at once: this run may stop early.
     *
     * @return array{off: array<string, list<string>>, state: string}
     */
    public function collect(bool $marked, bool $closed): array
    {
        $kept = $this->read($this->keptPath())['off'] ?? [];
        if (! $marked) {
            $state = match (true) {
                ! Schema::hasTable('users') || DB::table('users')->doesntExist() => self::LOST,
                $closed => self::UNSURE,
                default => self::KNOWN,
            };

            return ['off' => $this->merge($this->snapshot(), $kept), 'state' => $state];
        }
        $list = $this->read($this->path()) ?? ['off' => [], 'state' => self::LOST];
        $list['off'] = $this->merge($list['off'], $kept);
        if (! $closed) {
            $list['off'] = $this->merge($list['off'], $this->snapshot());
            $this->write($list['off'], $list['state']);
        }

        return $list;
    }

    /**
     * Every member with something off, from the database as it is now. A table or column that does not exist yet has nothing to hide.
     *
     * @return array<string, list<string>> "<id> <creation time>" => words
     */
    private function snapshot(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }
        $columns = array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn('users', $column));
        if ($columns === []) {
            return [];
        }
        // A database from before R9-25 has no links, so nothing can come back that somebody removed.
        $links = Schema::hasColumn('users', 'researcher_id') && Schema::hasTable('researchers') ? ['researcher_id'] : [];
        $people = $links === [] ? [] : self::people();
        $off = [];
        // Whoever sent "End my membership" is shown nowhere (R1-72). A backup from before does not know it, so everything counts as off.
        $left = Schema::hasColumn('users', 'membership_end_requested_at') ? ['membership_end_requested_at'] : [];
        foreach (DB::table('users')->select(['id', 'created_at', ...$left, ...$links, ...array_values($columns)])->orderBy('id')->cursor() as $row) {
            $leaves = $left !== [] && $row->membership_end_requested_at !== null;
            $words = $leaves
                ? array_keys($columns)
                : array_keys(array_filter($columns, fn (string $column) => ! $row->{$column}));
            if ($links !== []) {
                $words[] = $leaves ? self::ATLAS : self::link($row->researcher_id, $people);
            }
            if ($words !== []) {
                $off[self::key($row)] = $words;
            }
        }

        return $off;
    }

    /** @param array<string, list<string>> $off */
    public function write(array $off, string $state = self::KNOWN): void
    {
        $this->save($this->path(), $off, $state);
    }

    /**
     * After a restore: keeps the lines of members who are not in this backup.
     *
     * @param  array<string, list<string>>  $off
     */
    public function keepMissing(array $off): void
    {
        foreach (DB::table('users')->select(['id', 'created_at'])->orderBy('id')->cursor() as $row) {
            unset($off[self::key($row)]);
        }
        $off === [] ? $this->remove($this->keptPath()) : $this->save($this->keptPath(), $off, self::KNOWN);
    }

    /** @param array<string, list<string>> $off */
    private function save(string $path, array $off, string $state): void
    {
        $lines = [self::HEADS[$state]];
        foreach ($off as $key => $words) {
            $lines[] = $key.' '.implode(',', $words);
        }
        $lines[] = self::END;
        $old = umask(0077);
        try {
            $text = implode("\n", $lines)."\n";
            if (@file_put_contents($path.'.new', $text) !== strlen($text) || ! @rename($path.'.new', $path)) {
                @unlink($path.'.new');
                throw new RuntimeException('The switches of the members could not be written.');
            }
        } finally {
            umask($old);
        }
    }

    /** @return array{off: array<string, list<string>>, state: string}|null null when there is no file. A damaged one throws. */
    private function read(string $path): ?array
    {
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return null;
        }
        $lines = explode("\n", rtrim((string) @file_get_contents($path), "\n"));
        $state = array_search(array_shift($lines), self::HEADS, true);
        if ($state === false || array_pop($lines) !== self::END) {
            throw new MemberSwitchesException('The list '.basename($path).', with the switches that members had turned off, could not be read. See docs/DEPLOY.md, "If a restore fails".');
        }
        $off = [];
        foreach ($lines as $line) {
            if (! preg_match('/^(\d+ \d+) ((?:'.self::WORD.')(?:,(?:'.self::WORD.'))*)$/', $line, $m)) {
                throw new MemberSwitchesException('The list '.basename($path).', with the switches that members had turned off, could not be read. See docs/DEPLOY.md, "If a restore fails".');
            }
            $off[$m[1]] = explode(',', $m[2]);
        }

        return ['off' => $off, 'state' => $state];
    }

    /**
     * Both lists together: off in one of them is off.
     *
     * @param  array<string, list<string>>  $one
     * @param  array<string, list<string>>  $other
     * @return array<string, list<string>>
     */
    private function merge(array $one, array $other): array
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
            $rows = DB::table('users')->select(['id', 'created_at', 'researcher_id', ...array_values(self::COLUMNS)])->orderBy('id')->get();
            $people = self::people();
            foreach ($rows as $row) {
                $values = [];
                foreach ($off[self::key($row)] ?? [] as $word) {
                    if (str_starts_with($word, self::ATLAS)) {
                        // Two different words, from two lists, leave no link.
                        if ($row->researcher_id !== null && $word !== self::link($row->researcher_id, $people)) {
                            $values['researcher_id'] = null;
                        }
                    } elseif ($row->{self::COLUMNS[$word]}) {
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

    /**
     * When what members had switched off is lost: hides the photo, the directory entry, the Discord name and the link to the atlas
     * of everybody. Each member switches on again what should be seen (R1-75, decided by Tobi on 24 December 2026).
     *
     * @return int the number of members changed
     */
    public function hideAll(): int
    {
        return DB::table('users')
            ->where(function ($query): void {
                $query->whereNotNull('researcher_id');
                foreach (self::COLUMNS as $column) {
                    $query->orWhere($column, true);
                }
            })
            ->update([...array_fill_keys(array_values(self::COLUMNS), false), 'researcher_id' => null]);
    }

    public function delete(): void
    {
        $this->remove($this->path());
    }

    /** What restores left behind, for the nightly run. The caller has checked that no restore is unfinished. */
    public function deleteOld(): void
    {
        foreach ([$this->path() => 1, $this->path().'.new' => 1, $this->keptPath() => self::KEEP_DAYS, $this->keptPath().'.new' => 1] as $path => $days) {
            clearstatcache(true, $path);
            if (is_file($path) && (int) filemtime($path) < now()->subDays($days)->getTimestamp()) {
                $this->remove($path);
            }
        }
    }

    private function remove(string $path): void
    {
        clearstatcache(true, $path);
        if (is_file($path) && ! @unlink($path)) {
            throw new RuntimeException('The list of the switches could not be deleted.');
        }
    }

    /** @return array<int, int> the people somebody is linked to => creation time: ids can be used again after a restore */
    private static function people(): array
    {
        return DB::table('researchers')->whereIn('id', DB::table('users')->whereNotNull('researcher_id')->select('researcher_id'))
            ->pluck('created_at', 'id')->map(fn ($at) => $at === null ? 0 : CarbonImmutable::parse($at, 'UTC')->getTimestamp())->all();
    }

    /** @param  array<int, int>  $people */
    private static function link(mixed $id, array $people): string
    {
        return $id === null || ! isset($people[$id]) ? self::ATLAS : self::ATLAS.'-'.$id.'-'.$people[$id];
    }

    private static function key(object $row): string
    {
        return $row->id.' '.($row->created_at === null ? 0 : CarbonImmutable::parse($row->created_at, 'UTC')->getTimestamp());
    }

    private function keptPath(): string
    {
        return (string) preg_replace('/\.txt$/', '', $this->path()).'-kept.txt';
    }

    private function path(): string
    {
        return (string) config('ern.restore_switches');
    }
}
