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
 *
 * The note covers also what the rows meant then (`$plan`, R1-93): which row is new, and which member, entry or talk each other row leads
 * to. An address or a title can belong to somebody else by the time of the import, and then the numbers of the trial run say nothing.
 */
final class TrialRun
{
    public const MISSING = 'There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server. Start the trial run, read its numbers, then start the import.';

    public const CHANGED = 'Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server. Start the trial run again and compare its numbers and the skipped rows with the first one.';

    private const KEY = 'trial_run.';

    /**
     * @param  string  $path  the PATH of the file class
     * @param  array<int|string, mixed>  $plan  row numbers, ids and, for the kinds of membership, the present kind and mark: what the rows stand for in the database
     */
    public static function passed(string $path, array $plan = []): void
    {
        SystemValue::put(self::KEY.$path, self::note((string) StrictCsv::readSum($path), $plan));
    }

    /**
     * Uses up the note for the content that this run has read. Inside the transaction of the import and before its first change: then two
     * imports at the same moment cannot both have it, and a failed import gives it back.
     *
     * @param  array<int|string, mixed>  $plan  the same as at the trial run, looked up again
     */
    public static function use(string $path, array $plan = []): bool
    {
        $sum = StrictCsv::readSum($path);

        return $sum !== null && SystemValue::query()->where('key', self::KEY.$path)->where('value', self::note($sum, $plan))->delete() === 1;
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

    /**
     * Two checksums: one for the file and the version, one for the plan. So a refusal can say which of them does not fit.
     *
     * @param  string  $sum  the SHA-256 of the file
     * @param  array<int|string, mixed>  $plan
     */
    public static function note(string $sum, array $plan = []): string
    {
        return self::fileNote($sum).' '.hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    /** What to say when use() was false. */
    public static function refusal(string $path): string
    {
        $sum = StrictCsv::readSum($path);

        return $sum !== null && str_starts_with((string) SystemValue::query()->where('key', self::KEY.$path)->value('value'), self::fileNote($sum).' ') ? self::CHANGED : self::MISSING;
    }

    private static function fileNote(string $sum): string
    {
        return hash('sha256', $sum.' '.config('ern.version'));
    }
}
