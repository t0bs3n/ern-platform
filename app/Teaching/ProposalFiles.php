<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** The files of a proposal on the private disk (R3-18). R3-23 stores the speaker's slides here; R3-22 deletes them when sharing is withdrawn. */
final class ProposalFiles
{
    private const DISK = 'local';

    public static function folder(int $proposalId): string
    {
        return 'teaching/proposals/'.$proposalId;
    }

    /** True for a path R3-23 makes: only these are ever deleted by name. */
    public static function isSlidesPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#\Ateaching/proposals/\d+/slides-[A-Za-z0-9]{40}\.(?:pdf|pptx|odp)\z#', $path) === 1;
    }

    /** True when the path lies in this proposal's own folder (a path stored for another proposal is never served). */
    public static function belongsTo(mixed $path, int $proposalId): bool
    {
        return self::isSlidesPath($path) && str_starts_with($path, self::folder($proposalId).'/');
    }

    /**
     * Stores the file under a random name and returns its path on the private disk, or null if its content is not an
     * allowed type, or false if the disk could not write it. The type comes from the content, never from the name the
     * speaker gave (R3-23, as R3-05).
     */
    public static function storeSlides(UploadedFile $file, int $proposalId): string|false|null
    {
        $extension = UnitSlides::extensionOf($file);
        if ($extension === null) {
            return null;
        }
        $path = Storage::disk(self::DISK)->putFileAs(self::folder($proposalId), $file, 'slides-'.Str::random(40).'.'.$extension);

        return is_string($path) ? $path : false;
    }

    /**
     * Deletes slides files after the change that dropped them was saved. Other paths are skipped, a failure is
     * reported and never stops the caller.
     *
     * @param  array<int, string|null>  $paths
     */
    public static function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (! self::isSlidesPath($path)) {
                continue;
            }
            try {
                Storage::disk(self::DISK)->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Deletes the slides that the proposal named, and its folder when it is empty then. Slides that it does not name stay for
     * deleteLeftover(): after a restore they may be newer than the restored row, and the restore may still be undone (R1-65).
     */
    public static function deleteOwn(int $proposalId, ?string $path): void
    {
        if (self::belongsTo($path, $proposalId)) {
            self::deleteFiles([$path]);
        }
        // rmdir() takes an empty folder only.
        @rmdir(Storage::disk(self::DISK)->path(self::folder($proposalId)));
    }

    /**
     * Instead of deleteOwn() inside a restore (R1-65): the slides stay, so that a wrong restore can be undone. Their time is set to now,
     * because deleteLeftover() counts the days from it. A failure is reported and never stops the caller.
     */
    public static function keepForUndo(int $proposalId): void
    {
        try {
            $disk = Storage::disk(self::DISK);
            foreach (array_filter($disk->files(self::folder($proposalId)), self::isSlidesPath(...)) as $path) {
                touch($disk->path($path), now()->getTimestamp());
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Slides that no proposal and no unit names are kept this long: a wrong restore can be undone in the meantime (R1-59). */
    public const KEEP_LEFTOVER_DAYS = 60;

    /**
     * Deletes slides that no proposal and no teaching unit names (a unit also in its draft), and their folder when it is empty then. By
     * file and not by folder: after a restore a new proposal can get the number, and so the folder, of one that is gone. Only files of the
     * shape this class and UnitSlides make. Returns the number, or null when it did not work.
     */
    public static function deleteLeftover(): ?int
    {
        try {
            $disk = Storage::disk(self::DISK);
            $files = [...array_filter($disk->allFiles('teaching/proposals'), self::isSlidesPath(...)),
                ...array_filter($disk->allFiles('teaching/units'), UnitSlides::isStoredPath(...))];
            // Nobody has no account at all: the files are back after a total loss, and the database is not yet (R1-92).
            if (User::query()->doesntExist()) {
                return 0;
            }
            $named = array_flip(LectureProposal::query()->whereNotNull('slides_path')->pluck('slides_path')->all());
            foreach (TeachingUnit::query()->get(['id', 'slides_path', 'draft']) as $unit) {
                $named += array_flip(UnitSlides::paths($unit));
            }
            // During a restore the proposals are missing for a moment. The site goes down before the first table is touched, so
            // when it is still up here, the names above are complete.
            if (app()->isDownForMaintenance()) {
                return 0;
            }
            $before = now()->subDays(self::KEEP_LEFTOVER_DAYS)->getTimestamp();
            $deleted = 0;
            foreach ($files as $path) {
                if (isset($named[$path]) || $disk->lastModified($path) >= $before || ! $disk->delete($path)) {
                    continue;
                }
                $deleted++;
                // rmdir() takes an empty folder only, so an upload that comes in right now is safe.
                @rmdir($disk->path(dirname($path)));
            }

            return $deleted;
        } catch (Throwable $e) {
            Log::warning('Slides that nothing uses could not be deleted.', ['error' => $e::class]);

            return null;
        }
    }
}
