<?php

namespace App\Members;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The switches with which members hide themselves, kept through a restore (R1-63): the photo on About Us, the entry in the directory,
 * the Discord name in it and "Members may write to me" (R1-47). What was off before the restore is off after it. None of these is ever switched on. The link to the atlas (R9-25) is
 * kept in the same way: a link comes back only if it is the one the member had before the restore.
 *
 * While the restore runs, the list also lies outside the database (shared/storage/app/restore-switches.txt), because a second restore after
 * a failed one starts from a half-filled database. It counts only together with the mark of an unfinished restore (UnfinishedRestore).
 * One line per member: the id, the creation time, the words of what is off, or "on" when nothing is. No name and no address. So the list
 * also says whom it knows: a member of the restored backup without a line is hidden, because nobody knows what they had switched off, for
 * example after the loss of the database (R1-75, decided by Tobi on 24 December 2026).
 *
 * A second file beside it (…-kept.txt) holds the lines of members who are missing in the restored backup: if a newer backup is restored
 * next, they are back, and what they had off is off. Without it, or after its 31 days, they are hidden like everybody unknown. It counts with and without the mark, and goes after 31 days: no backup is older.
 */
class MemberSwitches
{
    /** The word in the file and its column. */
    private const COLUMNS = ['photo' => 'show_photo_on_about', 'directory' => 'listed_in_directory', 'discord' => 'show_discord_in_directory', 'messages' => 'members_may_write'];

    /** The word for "no link to the atlas". With a link it is "atlas-<person>-<creation time of the person>": only this one may stay. */
    private const ATLAS = 'atlas';

    /** The word for a member who has nothing off. */
    private const ON = 'on';

    private const HEAD = 'ern-restore-switches v1';

    /** The first line when the site was down for an unknown reason: the lines may be of a half-changed database. */
    private const HEAD_NOT_KNOWN = 'ern-restore-switches v1 not-known';

    private const END = 'end';

    /** "End my membership" was sent, or invitations by post are on, each with its time (R1-83). A restore must not lose them. */
    private const LEFT = 'left';

    private const POST = 'post';

    private const WORD = 'on|photo|directory|discord|messages|atlas(?:-\d+-\d+)?|left-\d+|post-\d+';

    private const KEEP_DAYS = 31;

    /**
     * What was off before this restore, and whether that is known for sure. Called while the maintenance page is up. With the mark
     * the database is half filled, so the list of the first run counts. If something opened the site in between ($closed is false),
     * members may have changed a switch, so the database counts too, and the result is written at once: this run may stop early. Whom the
     * list does not know stays unknown: their row came out of a backup.
     *
     * @return array{off: array<string, list<string>>, known: bool}
     */
    public function collect(bool $marked, bool $closed): array
    {
        $kept = $this->read($this->keptPath())['off'] ?? [];
        if (! $marked) {
            $now = $this->snapshot();

            return ['off' => $this->merge($now, $kept), 'known' => ! $closed || $now === []];
        }
        $list = $this->read($this->path()) ?? ['off' => [], 'known' => true];
        $list['off'] = $this->merge($list['off'], $kept);
        if (! $closed) {
            $list['off'] = $this->merge($list['off'], array_intersect_key($this->snapshot(), $list['off']));
            $this->write($list['off'], $list['known']);
        }

        return $list;
    }

    /**
     * Every member with what is off, from the database as it is now. A table or column that does not exist yet has nothing to hide.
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
        $post = Schema::hasColumn('users', 'invite_by_post') && Schema::hasColumn('users', 'invite_by_post_at') ? ['invite_by_post', 'invite_by_post_at'] : [];
        foreach (DB::table('users')->select(['id', 'created_at', ...$left, ...$post, ...$links, ...array_values($columns)])->orderBy('id')->cursor() as $row) {
            $leaves = $left !== [] && $row->membership_end_requested_at !== null;
            $words = $leaves
                ? array_keys($columns)
                : array_keys(array_filter($columns, fn (string $column) => ! $row->{$column}));
            if ($links !== []) {
                $words[] = $leaves ? self::ATLAS : self::link($row->researcher_id, $people);
            }
            if ($leaves) {
                $words[] = self::LEFT.'-'.CarbonImmutable::parse($row->membership_end_requested_at, 'UTC')->getTimestamp();
            }
            if ($post !== [] && $row->invite_by_post) {
                $words[] = self::POST.'-'.CarbonImmutable::parse($row->invite_by_post_at ?? now('UTC'), 'UTC')->getTimestamp();
            }
            $off[self::key($row)] = $words === [] ? [self::ON] : $words;
        }

        return $off;
    }

    /** @param array<string, list<string>> $off */
    public function write(array $off, bool $known = true): void
    {
        $this->save($this->path(), $off, $known);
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
        $off === [] ? $this->remove($this->keptPath()) : $this->save($this->keptPath(), $off, true);
    }

    /** @param array<string, list<string>> $off */
    private function save(string $path, array $off, bool $known): void
    {
        $lines = [$known ? self::HEAD : self::HEAD_NOT_KNOWN];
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

    /** @return array{off: array<string, list<string>>, known: bool}|null null when there is no file. A damaged one throws. */
    private function read(string $path): ?array
    {
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return null;
        }
        $lines = explode("\n", rtrim((string) @file_get_contents($path), "\n"));
        $head = array_shift($lines);
        if (! in_array($head, [self::HEAD, self::HEAD_NOT_KNOWN], true) || array_pop($lines) !== self::END) {
            throw new MemberSwitchesException('The list '.basename($path).', with the switches that members had turned off, could not be read. See docs/DEPLOY.md, "If a restore fails".');
        }
        $off = [];
        foreach ($lines as $line) {
            if (! preg_match('/^(\d+ \d+) ((?:'.self::WORD.')(?:,(?:'.self::WORD.'))*)$/', $line, $m)) {
                throw new MemberSwitchesException('The list '.basename($path).', with the switches that members had turned off, could not be read. See docs/DEPLOY.md, "If a restore fails".');
            }
            $off[$m[1]] = explode(',', $m[2]);
        }

        return ['off' => $off, 'known' => $head === self::HEAD];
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
     * Puts back "End my membership" and "invitations by post" that are newer than the backup (R1-83). One that is older and not in the
     * backup had been taken back before it, for example when a wrong restore is undone. The latest time counts. The same rule as in
     * `apply()`: only a row whose id and creation time both match. Whose membership has ended keeps nothing.
     *
     * Nothing is taken away: `left_again` and `post_again` count members who have it from the backup and did not have it before the
     * restore, `left_dropped` counts requests to leave that are older than the backup and not in it, `unknown` counts members whom the list does not know. The caller says so.
     *
     * @param  array<string, list<string>>  $off
     * @return array{left: int, post: int, left_again: int, post_again: int, left_dropped: int, unknown: int} numbers of members
     */
    public function applyWishes(array $off, CarbonImmutable $backupTime): array
    {
        return DB::transaction(function () use ($off, $backupTime): array {
            $count = [self::LEFT => 0, self::POST => 0, 'left_again' => 0, 'post_again' => 0, 'left_dropped' => 0, 'unknown' => 0];
            $rows = DB::table('users')->whereNull('membership_ended_at')->select(['id', 'created_at', 'membership_end_requested_at', 'invite_by_post', 'invite_by_post_at'])->orderBy('id')->get();
            foreach ($rows as $row) {
                if (! isset($off[self::key($row)])) {
                    $count['unknown']++;

                    continue;
                }
                $times = $before = [];
                foreach ($off[self::key($row)] as $word) {
                    if (($wish = self::wish($word)) !== null) {
                        $before[$wish[0]] = true;
                        if ($wish[1] >= $backupTime->getTimestamp()) {
                            $times[$wish[0]] = max($times[$wish[0]] ?? 0, $wish[1]);
                        }
                    }
                }
                $count['left_again'] += (int) ($row->membership_end_requested_at !== null && ! isset($before[self::LEFT]));
                $count['post_again'] += (int) ($row->invite_by_post && ! isset($before[self::POST]));
                $count['left_dropped'] += (int) (isset($before[self::LEFT]) && ! isset($times[self::LEFT]) && $row->membership_end_requested_at === null);
                $values = [];
                // Also over an older request in the backup: it was closed, and this one was sent later.
                $asked = isset($times[self::LEFT]) ? CarbonImmutable::createFromTimestampUTC($times[self::LEFT])->toDateTimeString() : null;
                if ($asked !== null && $asked !== $row->membership_end_requested_at) {
                    $values['membership_end_requested_at'] = $asked;
                    $count[self::LEFT]++;
                }
                $chose = isset($times[self::POST]) ? CarbonImmutable::createFromTimestampUTC($times[self::POST])->toDateTimeString() : null;
                if ($chose !== null && (! $row->invite_by_post || $chose !== $row->invite_by_post_at)) {
                    $values += ['invite_by_post' => true, 'invite_by_post_at' => $chose];
                    $count[self::POST]++;
                }
                if ($values !== []) {
                    DB::table('users')->where('id', $row->id)->update($values);
                }
            }

            return $count;
        });
    }

    /** @return array{string, int}|null the wish and its time, null for a switch */
    private static function wish(string $word): ?array
    {
        return preg_match('/\A('.self::LEFT.'|'.self::POST.')-(\d+)\z/', $word, $m) === 1 ? [$m[1], (int) $m[2]] : null;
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
                    if ($word === self::ON || self::wish($word) !== null) {
                        continue;
                    }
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
     * Hides every member whom the list does not know: photo, directory, Discord name, messages from members and link to the atlas. Each of them switches on again
     * what should be seen. After apply() and before the site opens.
     *
     * @param  array<string, list<string>>  $off
     * @return int the number of members changed
     */
    public function hideUnknown(array $off): int
    {
        return DB::transaction(function () use ($off): int {
            $changed = 0;
            foreach (DB::table('users')->select(['id', 'created_at', 'researcher_id', ...array_values(self::COLUMNS)])->orderBy('id')->get() as $row) {
                $shows = $row->researcher_id !== null || array_filter(self::COLUMNS, fn (string $column) => (bool) $row->{$column}) !== [];
                if ($shows && ! isset($off[self::key($row)])) {
                    DB::table('users')->where('id', $row->id)->update([...array_fill_keys(array_values(self::COLUMNS), false), 'researcher_id' => null]);
                    $changed++;
                }
            }

            return $changed;
        });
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
