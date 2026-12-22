<?php

namespace App\Console\Commands;

use App\Members\ProfilePhoto;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes profile photo files that no account names (R1-59). A restore can leave them: the photo was uploaded after the backup,
 * so the restored account does not know it. They wait until they are 60 days old, because a wrong restore can be undone with its
 * safety copy, and then the account names the file again. Counts only.
 */
#[Signature('ern:delete-unnamed-photos')]
#[Description('Delete profile photo files that no account has used for 60 days')]
class DeleteUnnamedPhotos extends Command
{
    public function handle(): int
    {
        $deleted = ProfilePhoto::deleteUnnamed();
        if ($deleted === null) {
            $this->error('Photo files without an account could not be deleted. The technical log names the error.');

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} photo file(s) without an account.");

        return self::SUCCESS;
    }
}
