<?php

namespace App\Console\Commands;

use App\Teaching\ProposalFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes slides of lecture proposals that no proposal names (R1-59, decided by Tobi on 22 December 2026). A restore can leave
 * them, with the whole folder: the proposal came in after the backup. As with the photos they wait until they are 60 days old,
 * so that a wrong restore can be undone. Counts only.
 */
#[Signature('ern:delete-leftover-slides')]
#[Description('Delete slides that no lecture proposal has used for 60 days')]
class DeleteLeftoverSlides extends Command
{
    public function handle(): int
    {
        $deleted = ProposalFiles::deleteLeftover();
        if ($deleted === null) {
            $this->error('Slides without a proposal could not be deleted. The technical log names the error.');

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} slides file(s) without a proposal.");

        return self::SUCCESS;
    }
}
