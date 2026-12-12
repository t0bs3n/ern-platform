<?php

namespace App\Conference;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Book of Abstracts of a conference as one PDF (R4-19). The file lies on the private disk, never under `public/`, under a
 * random name. The type is judged by the content (the fileinfo extension), never by the name the uploader gave; that name is never
 * stored, logged or shown. A path that does not match the pattern for this conference is never read, served or deleted, whatever
 * the column holds. Not scanned for viruses, and not part of the database backup (the originals stay in the ERN folder).
 */
final class BookPdf
{
    public const MAX_KILOBYTES = 40960;

    public const TOO_LARGE = 'The file is too large. At most 40 MB.';

    public const WRONG_TYPE = 'Choose a PDF file.';

    public const NOT_STORED = 'The file could not be stored. Please try again.';

    public const MISSING = 'The file is missing. Upload the PDF again.';

    public const PAGES = 'Enter the number of pages, from 1 to 2,000.';

    public const DISK = 'local';

    public static function isPdf(UploadedFile $file): bool
    {
        return $file->getMimeType() === 'application/pdf';
    }

    /** Stores the file under a random name (streamed) and returns its path, or null if it is not a PDF or the disk refused it. */
    public static function store(UploadedFile $file, int $conferenceId): ?string
    {
        if (! self::isPdf($file)) {
            return null;
        }
        try {
            $path = Storage::disk(self::DISK)->putFileAs('conferences/'.$conferenceId, $file, 'book-'.Str::random(40).'.pdf');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return is_string($path) ? $path : null;
    }

    /** True for a path this class made for this conference: only these are ever read, served or deleted. */
    public static function belongsTo(mixed $path, int $conferenceId): bool
    {
        return is_string($path) && preg_match('#\Aconferences/'.$conferenceId.'/book-[A-Za-z0-9]{40}\.pdf\z#', $path) === 1;
    }

    public static function isStoredPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#\Aconferences/\d+/book-[A-Za-z0-9]{40}\.pdf\z#', $path) === 1;
    }

    public static function exists(mixed $path, int $conferenceId): bool
    {
        if (! self::belongsTo($path, $conferenceId)) {
            return false;
        }
        try {
            return Storage::disk(self::DISK)->exists($path);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The full path on the disk, for streaming. Only for a path that belongs to the conference. */
    public static function absolutePath(string $path): string
    {
        return Storage::disk(self::DISK)->path($path);
    }

    /** Deletes the file after the change that dropped it has been saved. A disk error never stops the request: the row is the truth. */
    public static function deleteFile(mixed $path): void
    {
        if (! self::isStoredPath($path)) {
            return;
        }
        try {
            Storage::disk(self::DISK)->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** "12.4 MB", "850 KB". */
    public static function sizeText(int $bytes): string
    {
        // Binary units, as the 40 MB limit is counted: a file under the limit never shows more than 40 MB.
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, '.', '').' MB';
        }

        return number_format(max(1, (int) round($bytes / 1024)), 0, '.', '').' KB';
    }
}
