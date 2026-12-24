<?php

namespace App\Console\Commands;

use App\Atlas\AtlasBuilder;
use App\Atlas\AtlasFiles;
use App\Atlas\BuildFailed;
use App\Atlas\BuildStatus;
use App\Atlas\OrphanRows;
use App\Atlas\PeopleLayout;
use App\Backup\UnfinishedRestore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes the files of the atlas (R9-15): every night, and within a minute or a quarter of an hour when something was taken
 * away. The output and the log hold numbers and fixed words only, never a name and never an error message.
 */
#[Signature('ern:build-atlas {--if-stale : Only when the files are missing or out of date}')]
#[Description('Make the files that the atlas page reads')]
class BuildAtlas extends Command
{
    private const MEMORY = 256 * 1024 * 1024;

    public function handle(): int
    {
        if (self::isClosed()) {
            $this->line('The site is closed. No files were made.');

            return self::SUCCESS;
        }
        $quick = (bool) $this->option('if-stale');
        try {
            $result = AtlasFiles::locked(fn (): int => $this->make($quick), $quick ? 0 : 60);
        } catch (Throwable $e) {
            // Before the run began, for example without a place for the lock. It counts as a try, so it is not repeated every minute.
            if ($quick && ! rescue(fn () => BuildStatus::isDue(), true, report: false)) {
                return self::SUCCESS;
            }
            rescue(fn () => BuildStatus::begin(), report: false);

            return $this->failed($e);
        }
        if ($result === null && ! $quick) {
            $this->line('Another run is making the files right now.');
        }

        return $result ?? self::SUCCESS;
    }

    private function make(bool $quick): int
    {
        // Folders that nobody may read, for example when they could not be deleted right after an objection.
        AtlasFiles::delete(array_values(array_diff(AtlasFiles::folders(), BuildStatus::open())));
        if ($quick && ! BuildStatus::isDue()) {
            return self::SUCCESS;
        }
        $this->allowMemory();
        $failedBefore = BuildStatus::failingSince() !== null;
        BuildStatus::begin();
        if (! $quick) {
            $this->cleanUp();
        }
        $this->draw($quick);
        if (self::isClosed()) {
            // The drawing can take a minute. A restore that began meanwhile must not be read half done.
            BuildStatus::givenUp($failedBefore);
            $this->line('The site was closed meanwhile. No files were made.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        try {
            $made = app(AtlasBuilder::class)->make();
            if (! BuildStatus::publish($made['build'], $made['marks'], $made['works'], $made['reviewed'])) {
                AtlasFiles::delete([$made['build']]);

                throw new BuildFailed('closed');
            }
        } catch (Throwable $e) {
            if (isset($made)) {
                AtlasFiles::delete([$made['build']]);
            }
            if (self::gaveWay($e)) {
                BuildStatus::givenUp($failedBefore);
                $this->line('Something was taken away meanwhile. The files are made again within a minute.');

                return self::SUCCESS;
            }

            return $this->failed($e);
        }
        AtlasFiles::delete(array_values(array_diff(AtlasFiles::folders(), BuildStatus::open())));
        $this->info('Made: '.$made['works'].' works, '.$made['reviewed'].' of them reviewed, in '.(int) ceil(microtime(true) - $started).' seconds.');

        return self::SUCCESS;
    }

    private static function isClosed(): bool
    {
        return app()->isDownForMaintenance() || app(UnfinishedRestore::class)->exists();
    }

    /** Closed meanwhile, or an import of people that is still going on holds the mark: no failure. */
    private static function gaveWay(Throwable $e): bool
    {
        return ($e instanceof BuildFailed && $e->getMessage() === 'closed')
            || ($e instanceof QueryException && in_array($e->errorInfo[1] ?? null, [1205, 1213], true));
    }

    private function failed(Throwable $e): int
    {
        $word = match (true) {
            $e instanceof BuildFailed => $e->getMessage(),
            $e instanceof QueryException => 'database',
            default => 'other',
        };
        rescue(fn () => BuildStatus::failed($word), report: false);
        Log::error('The files of the atlas could not be made: '.$word.' ('.class_basename($e).').');
        $this->error('The files of the atlas could not be made: '.$word.'. The last ones stay, if there are any.');

        return self::FAILURE;
    }

    /** A leftover row does no harm in the files, so a problem here never stops the build. */
    private function cleanUp(): void
    {
        try {
            $gone = OrphanRows::delete();
            if ($gone > 0) {
                $this->line('Rows without a work deleted: '.$gone.'.');
            }
        } catch (Throwable $e) {
            Log::error('Rows without a work could not be deleted ('.class_basename($e).').');
        }
    }

    /** The places of the people move at night only. Old places do no harm, so a problem here never stops the build. */
    private function draw(bool $quick): void
    {
        try {
            if (! $quick || ! PeopleLayout::exists()) {
                $moved = app(PeopleLayout::class)->run();
                if ($moved > 0) {
                    $this->line('People with a new place in the drawing: '.$moved.'.');
                }
            }
        } catch (Throwable $e) {
            if (! $e instanceof BuildFailed) {
                Log::error('The people of the atlas could not be drawn ('.class_basename($e).').');
            }
        }
    }

    /** The scheduled job does not read the limits of the website (.user.ini). */
    private function allowMemory(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < self::MEMORY) {
            ini_set('memory_limit', (string) self::MEMORY);
        }
    }
}
