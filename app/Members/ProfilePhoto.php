<?php

namespace App\Members;

use App\Models\User;
use App\Support\CleanImage;
use App\Support\ImageRefused;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * A member's profile photo (R8-17). The file lives on the private disk under `photos/<40 random characters>.jpg` and
 * is served only by a controller that checks who asks. The name the member's computer gave is never used.
 *
 * A replaced or removed file is deleted after the change is saved, so a failed save never loses the old photo.
 * Only a path made by this class is ever read or deleted (isStoredPath), whatever the column holds.
 */
final class ProfilePhoto
{
    public const DISK = 'local';

    /** The only shape of a path this class made. */
    private const PATH = '/\Aphotos\/[A-Za-z0-9]{40}\.jpg\z/';

    public static function isStoredPath(mixed $path): bool
    {
        return is_string($path) && preg_match(self::PATH, $path) === 1;
    }

    /**
     * Cleans the upload, stores it and makes it the member's photo.
     *
     * @throws ImageRefused when the file is not accepted; nothing is stored then
     */
    public function save(User $member, UploadedFile $file): void
    {
        $jpeg = CleanImage::square($file);

        $path = 'photos/'.Str::random(40).'.jpg';
        if (! Storage::disk(self::DISK)->put($path, $jpeg)) {
            throw new \RuntimeException('The photo could not be written.');
        }

        $this->replace($member, $path);
    }

    public function remove(User $member): void
    {
        $this->replace($member, null);
    }

    /** Deletes a stored photo file. A path of another shape, a missing file or a disk error never stops the caller. */
    public static function deleteFile(?string $path): void
    {
        if (! self::isStoredPath($path)) {
            return;
        }

        try {
            Storage::disk(self::DISK)->delete($path);
        } catch (Throwable $e) {
            Log::warning('A profile photo file could not be deleted.', ['error' => $e::class]);
        }
    }

    /** The bytes of the member's stored photo, or null (no photo, a path not made here, a missing file). */
    public static function bytes(?string $path): ?string
    {
        if (! self::isStoredPath($path)) {
            return null;
        }

        try {
            $disk = Storage::disk(self::DISK);

            return $disk->exists($path) ? $disk->get($path) : null;
        } catch (Throwable $e) {
            Log::warning('A profile photo file could not be read.', ['error' => $e::class]);

            return null;
        }
    }

    /** Photo files that no account names are kept this long: a wrong restore can be undone in the meantime (R1-59). */
    public const KEEP_UNNAMED_DAYS = 60;

    /**
     * Deletes photo files that no account names. After a restore a photo uploaded since the backup would stay for good, even
     * when the member leaves. Backups go back 30 days, so such a file is at most 30 days old at the restore and stays for at
     * least 30 more. Only files of the shape this class makes. Returns the number, or null when it did not work.
     */
    public static function deleteUnnamed(): ?int
    {
        try {
            $disk = Storage::disk(self::DISK);
            $files = array_values(array_filter($disk->files('photos'), self::isStoredPath(...)));
            // During a restore the accounts are missing for a moment, and every photo would look unused. The site is down then;
            // the job can still run when it was started a second before. Nobody has no account at all.
            if (app()->isDownForMaintenance() || User::query()->doesntExist()) {
                return 0;
            }
            $named = array_flip(User::query()->whereNotNull('photo_path')->pluck('photo_path')->all());
            $before = now()->subDays(self::KEEP_UNNAMED_DAYS)->getTimestamp();
            $deleted = 0;
            if (app()->isDownForMaintenance()) {
                return 0;
            }
            foreach ($files as $path) {
                if (! isset($named[$path]) && $disk->lastModified($path) < $before && $disk->delete($path)) {
                    $deleted++;
                }
            }

            return $deleted;
        } catch (Throwable $e) {
            Log::warning('Photo files without an account could not be deleted.', ['error' => $e::class]);

            return null;
        }
    }

    /** The photo as a `data:` address for "Download my data", or null. */
    public static function dataUri(User $member): ?string
    {
        $bytes = self::bytes($member->photo_path);

        return $bytes === null ? null : 'data:image/jpeg;base64,'.base64_encode($bytes);
    }

    /**
     * Sets or empties the photo columns in one step with the member's row locked, so two changes at the same
     * moment cannot leave a file nobody points to. The old file goes after the commit.
     */
    private function replace(User $member, ?string $newPath): void
    {
        try {
            DB::transaction(function () use ($member, $newPath) {
                $row = User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
                // A new photo is never stored for an account that ended or was never approved (an upload racing "End membership").
                if ($newPath !== null && ($row->membership_ended_at !== null || $row->approved_at === null)) {
                    throw new \RuntimeException('This account cannot have a photo.');
                }
                $old = $row->photo_path;

                $changes = ['photo_path' => $newPath, 'photo_updated_at' => $newPath === null ? null : now()];
                $row->forceFill($changes)->save();
                $member->forceFill($changes)->syncOriginalAttributes(array_keys($changes));

                DB::afterCommit(fn () => self::deleteFile($old));
            });
        } catch (Throwable $e) {
            self::deleteFile($newPath);
            throw $e;
        }
    }
}
