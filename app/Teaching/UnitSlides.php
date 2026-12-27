<?php

namespace App\Teaching;

use App\Models\TeachingUnit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The speaker's slides of a teaching unit (R3-05). The files lie on the private disk, never under
 * `public/`, under a random name whose extension comes from the type found in the content. The
 * name the uploader gave is never stored, logged or shown. The files are not scanned for viruses.
 * The package (R3-09) and the speaker's own page (R3-22) use the same class.
 */
final class UnitSlides
{
    /** What the content may be (found by the fileinfo extension) and the extension it gets. */
    public const TYPES = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
    ];

    public const LABELS = ['pdf' => 'PDF', 'pptx' => 'PowerPoint', 'odp' => 'OpenDocument'];

    public const MAX_KILOBYTES = 25600;

    public const TOO_LARGE = 'The file is too large. At most 25 MB.';

    public const WRONG_TYPE = 'Choose a PDF, PowerPoint (.pptx) or OpenDocument (.odp) file.';

    private const DISK = 'local';

    /** The extension for the type found in the content, or null when it is not an allowed type. */
    public static function extensionOf(UploadedFile $file): ?string
    {
        $type = $file->getMimeType();

        return is_string($type) ? (self::TYPES[$type] ?? null) : null;
    }

    /** Stores the file under a random name and returns its path on the private disk, or null if it is not an allowed type. */
    public static function store(UploadedFile $file, int $unitId): ?string
    {
        $extension = self::extensionOf($file);
        if ($extension === null) {
            return null;
        }
        $path = Storage::disk(self::DISK)->putFileAs('teaching/units/'.$unitId, $file, 'slides-'.Str::random(40).'.'.$extension);

        return is_string($path) ? $path : null;
    }

    /**
     * Every slides file the unit points to: the published one and the one in the draft.
     *
     * @return list<string>
     */
    public static function paths(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $paths = [];
        foreach ([$unit->slides_path, $draft['slides_path'] ?? null] as $path) {
            if (is_string($path) && $path !== '' && ! in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** True for a path this class made: only these are ever read or deleted. */
    /** The only policy a response may carry instead of the site's own (see SecurityHeaders). */
    public const DOWNLOAD_CSP = "sandbox; default-src 'none'";

    public static function isStoredPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#\Ateaching/units/\d+/slides-[A-Za-z0-9]{40}\.(?:pdf|pptx|odp)\z#', $path) === 1;
    }

    /**
     * Deletes the files, after the change that dropped them has been saved. A file that is gone, or a
     * disk that fails, never stops the request: the row is the truth, and a file left behind is only wasted space.
     *
     * @param  array<int, string|null>  $paths
     */
    public static function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (! self::isStoredPath($path)) {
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
     * The files that a deleted unit named, and its folder when it is empty then. Others stay for ProposalFiles::deleteLeftover(): after a
     * restore they may be newer than the restored unit, and the restore may still be undone (R1-92).
     *
     * @param  list<string>  $paths  from paths(), read under the lock
     */
    public static function deleteOwn(int $unitId, array $paths): void
    {
        $folder = 'teaching/units/'.$unitId;
        self::deleteFiles(array_filter($paths, fn (string $path) => str_starts_with($path, $folder.'/')));
        // rmdir() takes an empty folder only.
        @rmdir(Storage::disk(self::DISK)->path($folder));
    }

    public static function contentType(string $extension): string
    {
        return array_search($extension, self::TYPES, true) ?: 'application/octet-stream';
    }

    /**
     * Where a download reads from: the draft's file if the draft has one, else the published file.
     *
     * @return array{path: string, ext: string, draft: bool}|null
     */
    public static function downloadPath(TeachingUnit $unit): ?array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        if (is_string($draft['slides_path'] ?? null) && is_string($draft['slides_ext'] ?? null)) {
            return ['path' => $draft['slides_path'], 'ext' => $draft['slides_ext'], 'draft' => true];
        }
        if (is_string($unit->slides_path) && is_string($unit->slides_ext)) {
            return ['path' => $unit->slides_path, 'ext' => $unit->slides_ext, 'draft' => false];
        }

        return null;
    }

    /**
     * What the editor shows: the slides after publishing the draft, and whether they are published or new.
     *
     * @return array{ext: string, new: bool}|null
     */
    public static function state(TeachingUnit $unit): ?array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        if (array_key_exists('slides_path', $draft)) {
            return is_string($draft['slides_path']) && is_string($draft['slides_ext']) ? ['ext' => $draft['slides_ext'], 'new' => true] : null;
        }

        return is_string($unit->slides_path) && is_string($unit->slides_ext) ? ['ext' => $unit->slides_ext, 'new' => false] : null;
    }
}
