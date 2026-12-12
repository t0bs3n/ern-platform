<?php

namespace App\Conference;

use App\Models\ConferenceSponsor;
use App\Support\CleanImage;
use App\Support\ImageRefused;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The logo files of sponsors (R4-18). A file lives on the private disk under `sponsors/<conference id>/<40 random characters>.png`
 * and is served only by SponsorLogoController. The name the uploader's computer gave is never used or stored.
 * Only a path made by this class (and for the right conference) is ever read or deleted, whatever the column holds.
 * Modelled on App\Members\ProfilePhoto.
 */
final class SponsorLogo
{
    public const DISK = 'local';

    public static function isStoredPath(mixed $path, int $conferenceId): bool
    {
        return is_string($path)
            && preg_match('/\Asponsors\/(\d+)\/[A-Za-z0-9]{40}\.png\z/', $path, $m) === 1
            && (int) $m[1] === $conferenceId;
    }

    /**
     * Cleans the upload and writes it. Nothing is written when the file is refused.
     *
     * @return array{path: string, width: int, height: int}
     *
     * @throws ImageRefused
     */
    public static function store(int $conferenceId, UploadedFile $file): array
    {
        $logo = CleanImage::fit($file, 800, 400);

        $path = 'sponsors/'.$conferenceId.'/'.Str::random(40).'.png';
        if (! Storage::disk(self::DISK)->put($path, $logo['png'])) {
            throw new \RuntimeException('The logo could not be written.');
        }

        return ['path' => $path, 'width' => $logo['width'], 'height' => $logo['height']];
    }

    /** Deletes a stored logo file. A path of another shape, a missing file or a disk error never stops the caller. */
    public static function deleteFile(?string $path, int $conferenceId): void
    {
        if (! self::isStoredPath($path, $conferenceId)) {
            return;
        }

        try {
            Storage::disk(self::DISK)->delete($path);
        } catch (Throwable $e) {
            Log::warning('A sponsor logo file could not be deleted.', ['error' => $e::class]);
        }
    }

    /** The bytes of the sponsor's stored logo, or null (no logo, a path not made here, a missing file). */
    public static function bytes(ConferenceSponsor $sponsor): ?string
    {
        $path = $sponsor->logo_path;
        if (! self::isStoredPath($path, (int) $sponsor->conference_id)) {
            return null;
        }

        try {
            $disk = Storage::disk(self::DISK);

            return $disk->exists($path) ? $disk->get($path) : null;
        } catch (Throwable $e) {
            Log::warning('A sponsor logo file could not be read.', ['error' => $e::class]);

            return null;
        }
    }
}
