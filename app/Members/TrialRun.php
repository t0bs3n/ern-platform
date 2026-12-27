<?php

namespace App\Members;

use App\Models\SystemValue;

/**
 * Remembers which file the last green trial run of an import has read (R1-92). An import writes only what a trial run has shown: between
 * the two runs the file on the server can be replaced, and a smaller one would be accepted just as well. It would replace all links of the
 * atlas, or use up the import of the members, which runs once.
 *
 * Kept in the database of the site, one note for each place of a file. The note is a checksum of the file and of the version of the
 * platform: nothing about the content can be read from it, and after an upload, which can change the rules, a new trial run is needed. A
 * restore deletes all notes.
 */
final class TrialRun
{
    public const MISSING = 'There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server. Start the trial run, read its numbers, then start the import.';

    private const KEY = 'trial_run.';

    /** @param  string  $path  the PATH of the file class */
    public static function passed(string $path): void
    {
        SystemValue::put(self::KEY.$path, self::note((string) StrictCsv::readSum($path)));
    }

    /**
     * Uses up the note for the content that this run has read. Inside the transaction of the import and before its first change: then two
     * imports at the same moment cannot both have it, and a failed import gives it back.
     */
    public static function use(string $path): bool
    {
        $sum = StrictCsv::readSum($path);

        return $sum !== null && SystemValue::query()->where('key', self::KEY.$path)->where('value', self::note($sum))->delete() === 1;
    }

    /** At the start of every trial run. */
    public static function forget(string $path): void
    {
        SystemValue::forget(self::KEY.$path);
    }

    public static function forgetAll(): void
    {
        SystemValue::query()->where('key', 'like', self::KEY.'%')->delete();
    }

    /** @param  string  $sum  the SHA-256 of the file */
    public static function note(string $sum): string
    {
        return hash('sha256', $sum.' '.config('ern.version'));
    }
}
