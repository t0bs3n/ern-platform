<?php

namespace App\Teaching;

use App\Models\TeachingUnit;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Builds the zip of a teaching package (R3-09) in a temporary file on the private disk
 * (`storage/app/private/tmp`, never under `public/`). The name of the file is random and the file is opened with
 * CREATE and EXCL, so it is always a new file. The names inside the zip come from the fixed list of `Package`,
 * under the folder `ern-unit-<slug>/`. A slides file is added as it is and is never opened as an archive.
 * The caller sends the file and deletes it afterwards; on any failure here the file is removed first.
 */
class PackageZip
{
    public const DISK = 'local';

    public const TMP_DIR = 'tmp';

    /** Every temporary file starts with this and nothing else is ever touched by the sweep. */
    public const TMP_PREFIX = 'package-';

    public function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * @param  list<array{name: string, label: string, type: string, ready: bool, listed: bool, text: string|null, slides: bool}>  $files  Only ready files are written.
     * @param  string|null  $slidesAbsPath  The path of the real slides file, for the entry marked `slides`.
     * @return string The absolute path of the temporary zip.
     *
     * @throws RuntimeException when the zip cannot be made (the file is gone then)
     */
    public function build(TeachingUnit $unit, array $files, ?string $slidesAbsPath): string
    {
        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory(self::TMP_DIR);
        $relative = self::TMP_DIR.'/'.self::TMP_PREFIX.Str::random(40).'.zip';
        $absolute = $disk->path($relative);
        $folder = Package::folder((string) $unit->slug);

        $zip = null;
        $open = false;
        try {
            $zip = new ZipArchive;
            if ($zip->open($absolute, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('The package file could not be opened.');
            }
            $open = true;
            foreach ($files as $file) {
                if (! $file['ready']) {
                    continue;
                }
                $entry = $folder.'/'.$file['name'];
                if ($file['slides']) {
                    if ($slidesAbsPath === null || ! $zip->addFile($slidesAbsPath, $entry)) {
                        throw new RuntimeException('The slides could not be added.');
                    }
                    $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                } elseif (! $zip->addFromString($entry, (string) $file['text'])) {
                    throw new RuntimeException('A file could not be added.');
                }
            }
            $closed = $zip->close();
            $open = false;
            if (! $closed) {
                throw new RuntimeException('The package file could not be written.');
            }
        } catch (Throwable $e) {
            // An archive still open would write its file when it is destroyed, after the removal below.
            // Only an archive that is still open may be closed: closing it twice throws and would skip the removal.
            if ($open && $zip instanceof ZipArchive) {
                try {
                    $zip->unchangeAll();
                    $zip->close();
                } catch (Throwable) {
                    // The removal below runs all the same.
                }
            }
            self::remove($absolute);
            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
        }

        return $absolute;
    }

    /** Deletes a temporary file and the temporary name ZipArchive may have left beside it. */
    public static function remove(string $absolute): void
    {
        foreach ([$absolute, ...(glob($absolute.'.*') ?: [])] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
