<?php

namespace App\Atlas;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The folders with the generated files of the atlas (R9-15). Private: only AtlasDataController reads them for an address,
 * after BuildStatus::isOpen(). Nothing here decides which folder is valid, that is App\Atlas\BuildStatus.
 */
final class AtlasFiles
{
    /** The form of the files. A new number makes every older folder invalid. */
    public const FORMAT = 1;

    public const NAMES = ['meta.json', 'works.json', 'links.json'];

    private const FOLDER = '/\A\d{1,3}-[A-Za-z0-9]{24}\z/';

    public static function root(): string
    {
        return Storage::disk('local')->path('atlas');
    }

    /** Never with a name that did not come from newName(): the name can stand in an address (R9-17). */
    public static function path(string $build, string $file = ''): string
    {
        return self::root().'/'.$build.($file === '' ? '' : '/'.$file);
    }

    public static function newName(): string
    {
        return self::FORMAT.'-'.Str::random(24);
    }

    public static function make(string $build): void
    {
        if (! rescue(fn () => File::ensureDirectoryExists(self::path($build), 0700) ?? true, false, report: false) || ! is_dir(self::path($build))) {
            throw new BuildFailed('disk');
        }
    }

    public static function exists(string $build): bool
    {
        return preg_match(self::FOLDER, $build) === 1 && str_starts_with($build, self::FORMAT.'-') && is_file(self::path($build, 'meta.json'));
    }

    /** @param  resource  $file */
    public static function put($file, string $text): void
    {
        // A full disk writes less than asked, or nothing.
        if (@fwrite($file, $text) !== strlen($text)) {
            throw new BuildFailed('disk');
        }
    }

    public static function write(string $build, string $file, string $text): void
    {
        if (@file_put_contents(self::path($build, $file), $text) !== strlen($text)) {
            throw new BuildFailed('disk');
        }
    }

    /** The same file once more, compressed. */
    public static function pack(string $build, string $file): void
    {
        $from = @fopen(self::path($build, $file), 'rb');
        $to = @gzopen(self::path($build, $file.'.gz'), 'wb9');
        if ($from === false || $to === false) {
            throw new BuildFailed('disk');
        }
        while (! feof($from)) {
            $text = (string) fread($from, 262144);
            if ($text !== '' && gzwrite($to, $text) !== strlen($text)) {
                throw new BuildFailed('disk');
            }
        }
        fclose($from);
        if (! gzclose($to)) {
            throw new BuildFailed('disk');
        }
    }

    /** @return list<string> */
    public static function folders(): array
    {
        return array_values(array_filter(@scandir(self::root()) ?: [], fn (string $name) => preg_match(self::FOLDER, $name) === 1));
    }

    /** @param  list<string>  $builds */
    public static function delete(array $builds): void
    {
        foreach ($builds as $build) {
            if (preg_match(self::FOLDER, $build) === 1) {
                File::deleteDirectory(self::path($build));
            }
        }
    }

    /**
     * One run at a time, on whichever way it was started. The lock ends with the process.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @return T|null null when another run holds the lock
     */
    public static function locked(callable $run, int $waitSeconds = 0): mixed
    {
        rescue(fn () => File::ensureDirectoryExists(self::root(), 0700), report: false);
        $lock = @fopen(self::root().'/build.lock', 'c');
        if ($lock === false) {
            throw new BuildFailed('disk');
        }
        try {
            for ($until = microtime(true) + $waitSeconds; ! flock($lock, LOCK_EX | LOCK_NB); usleep(500000)) {
                if (microtime(true) >= $until) {
                    return null;
                }
            }

            return $run();
        } finally {
            fclose($lock);
        }
    }
}
