<?php

namespace App\Console\Commands;

use App\Teaching\PackageZip;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes temporary package files that were left behind (R3-09): a crash between building and sending, or the
 * temporary name ZipArchive makes while writing. Only plain files in `storage/app/private/tmp` whose name starts
 * with "package-" and that are older than one hour. Nothing else is ever touched. Reports the number only.
 */
#[Signature('ern:delete-package-temp')]
#[Description('Delete leftover temporary teaching package files older than one hour')]
class DeletePackageTemp extends Command
{
    public const KEEP_SECONDS = 3600;

    public function handle(): int
    {
        $folder = Storage::disk(PackageZip::DISK)->path(PackageZip::TMP_DIR);
        $deleted = 0;
        $limit = time() - self::KEEP_SECONDS;

        foreach (glob($folder.'/'.PackageZip::TMP_PREFIX.'*') ?: [] as $path) {
            if (is_link($path) || ! is_file($path) || (int) @filemtime($path) > $limit) {
                continue;
            }
            if (@unlink($path)) {
                $deleted++;
            }
        }

        $this->info("Deleted {$deleted} leftover package file(s).");

        return self::SUCCESS;
    }
}
