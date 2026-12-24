<?php

namespace App\Atlas;

use App\Models\SystemValue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which generated files of the atlas are valid (R9-15): the only reader and writer of the `atlas.*` values.
 *
 * A folder counts only while its name stands here together with the epoch of now. The epoch is a random word that
 * close() changes. So the files are closed in the same transaction as an objection, also when they cannot be deleted at
 * once, and close() locks one row only. The word is random and no counter: a backup that is put back could repeat a number.
 */
final class BuildStatus
{
    public const EPOCH = 'atlas.epoch';

    /** "<folder> <epoch>" */
    public const BUILD = 'atlas.build';

    /** The build before, in the same form: open pages may read it for a while. */
    public const PREVIOUS = 'atlas.previous';

    public const BUILT_AT = 'atlas.built_at';

    public const WORKS = 'atlas.works';

    public const REVIEWED = 'atlas.reviewed';

    /** "<time> <random word>" */
    public const STALE_AT = 'atlas.stale_at';

    /** "<time> <epoch>": after close() nothing has been tried yet. */
    public const TRIED_AT = 'atlas.tried_at';

    public const FAILING_SINCE = 'atlas.failing_since';

    public const LAST_ERROR = 'atlas.last_error';

    /** `stopped` is written at the start, so a run that is killed has left its word. */
    public const ERRORS = ['stopped', 'time', 'disk', 'check', 'database', 'other'];

    public const WAIT_MINUTES = 15;

    public const PREVIOUS_MINUTES = 15;

    /** The build to read now, or null when there is none. */
    public static function current(): ?string
    {
        return self::valid(self::values())[0];
    }

    /** To be asked at every request for a file: the build of now, and for a quarter of an hour the one before it. */
    public static function isOpen(string $build): bool
    {
        return in_array($build, self::open(), true);
    }

    /** @return list<string> The folders that may be read; every other one can go. */
    public static function open(): array
    {
        return array_values(array_filter(self::valid(self::values()), fn (?string $build) => $build !== null));
    }

    /** Something changed: the files are made again within a quarter of an hour. It never lets a decision fail. */
    public static function stale(): void
    {
        // The mark comes after the change, so a build that reads the mark has read the change too.
        DB::afterCommit(fn () => rescue(fn () => SystemValue::put(self::STALE_AT, self::now().' '.Str::random(12))));
    }

    /**
     * A person or an abstract must not be readable any longer. Closes all files with the transaction of the caller, also
     * those of a run that is still going on, and deletes them after it. The next minute makes new ones.
     */
    public static function close(): void
    {
        SystemValue::query()->upsert([['key' => self::EPOCH, 'value' => Str::random(24)]], ['key'], ['value']);
        // The folders of now: a build that begins after this one is not touched.
        $folders = AtlasFiles::folders();
        DB::afterCommit(fn () => rescue(fn () => AtlasFiles::delete($folders)));
    }

    /** Whether the minute run has something to do. */
    public static function isDue(): bool
    {
        $values = self::values();
        if (! isset($values[self::STALE_AT]) && self::valid($values)[0] !== null) {
            return false;
        }
        [$time, $epoch] = self::pair($values[self::TRIED_AT] ?? null);

        return $time === null || $epoch !== ($values[self::EPOCH] ?? null) || CarbonImmutable::parse($time)->lte(now()->subMinutes(self::WAIT_MINUTES));
    }

    public static function begin(): void
    {
        $epoch = SystemValue::query()->firstOrCreate(['key' => self::EPOCH], ['value' => Str::random(24)])->value;
        SystemValue::query()->firstOrCreate(['key' => self::FAILING_SINCE], ['value' => self::now()]);
        SystemValue::put(self::TRIED_AT, self::now().' '.$epoch);
        SystemValue::put(self::LAST_ERROR, 'stopped');
    }

    /** @return array{epoch: ?string, stale: ?string} What a build remembers from its first read. */
    public static function marks(): array
    {
        $values = self::values();

        return ['epoch' => $values[self::EPOCH] ?? null, 'stale' => $values[self::STALE_AT] ?? null];
    }

    /**
     * Opens a finished build. False when the files were closed while it was made: then it must never open.
     *
     * @param  array{epoch: ?string, stale: ?string}  $marks
     */
    public static function publish(string $build, array $marks, int $works, int $reviewed): bool
    {
        return DB::transaction(function () use ($build, $marks, $works, $reviewed): bool {
            $epoch = SystemValue::query()->whereKey(self::EPOCH)->lockForUpdate()->first()?->value;
            if ($epoch === null || $epoch !== $marks['epoch']) {
                return false;
            }
            SystemValue::put(self::PREVIOUS, self::values()[self::BUILD] ?? '');
            SystemValue::put(self::BUILD, $build.' '.$epoch);
            SystemValue::put(self::BUILT_AT, self::now());
            SystemValue::put(self::WORKS, (string) $works);
            SystemValue::put(self::REVIEWED, (string) $reviewed);
            SystemValue::forget(self::FAILING_SINCE, self::LAST_ERROR);
            if ($marks['stale'] !== null) {
                // Only the mark this build has seen: a newer one stays for the next.
                SystemValue::query()->whereKey(self::STALE_AT)->where('value', $marks['stale'])->delete();
            }

            return true;
        });
    }

    public static function failed(string $word): void
    {
        SystemValue::put(self::LAST_ERROR, in_array($word, self::ERRORS, true) ? $word : 'other');
    }

    /** The run was given up because the files were closed meanwhile. That is no failure, and the next minute tries again. */
    public static function givenUp(bool $failedBefore): void
    {
        SystemValue::forget(self::TRIED_AT, self::LAST_ERROR, ...($failedBefore ? [] : [self::FAILING_SINCE]));
    }

    public static function failingSince(): ?CarbonImmutable
    {
        return SystemValue::time(self::FAILING_SINCE);
    }

    /** For the System page and the check before the launch. */
    public static function sentence(): string
    {
        $values = self::values();
        if (self::valid($values)[0] === null || ! isset($values[self::BUILT_AT])) {
            return 'not made yet';
        }

        $works = (int) ($values[self::WORKS] ?? 0);

        return 'made on '.CarbonImmutable::parse($values[self::BUILT_AT])->utc()->format('j F Y, H:i').' UTC, '.number_format($works).($works === 1 ? ' work' : ' works');
    }

    /** For the overview: after a day of failures, or after an hour when there are no files at all. */
    public static function warningSince(): ?CarbonImmutable
    {
        $since = self::failingSince();

        return $since !== null && $since->lte(self::current() === null ? now()->subHour() : now()->subDay()) ? $since : null;
    }

    /**
     * @param  array<string, string>  $values
     * @return array{?string, ?string} the build of now and the one before it
     */
    private static function valid(array $values): array
    {
        $open = fn (string $key): ?string => (self::pair($values[$key] ?? null)[1] ?? '') === ($values[self::EPOCH] ?? null)
            && AtlasFiles::exists((string) self::pair($values[$key])[0]) ? self::pair($values[$key])[0] : null;
        $before = isset($values[self::BUILT_AT]) && CarbonImmutable::parse($values[self::BUILT_AT])->gt(now()->subMinutes(self::PREVIOUS_MINUTES));

        return [$open(self::BUILD), $before ? $open(self::PREVIOUS) : null];
    }

    /** @return array{?string, ?string} */
    private static function pair(?string $value): array
    {
        $parts = explode(' ', (string) $value);

        return count($parts) === 2 ? [$parts[0], $parts[1]] : [null, null];
    }

    /** @return array<string, string> */
    private static function values(): array
    {
        return SystemValue::query()->whereIn('key', [
            self::EPOCH, self::BUILD, self::PREVIOUS, self::BUILT_AT, self::WORKS, self::STALE_AT, self::TRIED_AT,
        ])->pluck('value', 'key')->all();
    }

    private static function now(): string
    {
        return now()->toIso8601String();
    }
}
