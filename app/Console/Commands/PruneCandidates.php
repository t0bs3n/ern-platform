<?php

namespace App\Console\Commands;

use App\Models\PublicationCandidate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Deletes decided candidates 180 days after the decision (R2-16). New ones are never deleted. Reports only the number. */
#[Signature('ern:prune-candidates')]
#[Description('Delete decided article candidates 180 days after the decision')]
class PruneCandidates extends Command
{
    public function handle(): int
    {
        $deleted = PublicationCandidate::where('status', '!=', PublicationCandidate::NEW)
            ->whereNotNull('decided_at')
            ->where('decided_at', '<=', now()->subDays(PublicationCandidate::KEEP_DECIDED_DAYS))
            ->delete();

        $this->info("Deleted {$deleted} decided candidate(s).");

        return self::SUCCESS;
    }
}
