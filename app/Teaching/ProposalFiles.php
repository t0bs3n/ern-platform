<?php

namespace App\Teaching;

use Illuminate\Http\UploadedFile;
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

    /** Removes the folder. A failure is reported and never stops the caller. */
    public static function deleteFolder(int $proposalId): void
    {
        try {
            Storage::disk(self::DISK)->deleteDirectory(self::folder($proposalId));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
