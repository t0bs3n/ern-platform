<?php

namespace App\Console\Commands;

use App\Teaching\ProposalFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes slides that no lecture proposal (R1-59, decided by Tobi on 22 December 2026) and no teaching unit (R1-92) names. A restore
 * can leave them, with the whole folder: the proposal came in after the backup. As with the photos they wait until they are 60 days old,
 * so that a wrong restore can be undone. Counts only.
 */
#[Signature('ern:delete-leftover-slides')]
#[Description('Delete slides that no lecture proposal and no teaching unit has used for 60 days')]
class DeleteLeftoverSlides extends Command
{
    public function handle(): int
    {
        $deleted = ProposalFiles::deleteLeftover();
        if ($deleted === null) {
            $this->error('Slides that nothing uses could not be deleted. The technical log names the error.');

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} slides file(s) that nothing uses.");

        return self::SUCCESS;
    }
}
