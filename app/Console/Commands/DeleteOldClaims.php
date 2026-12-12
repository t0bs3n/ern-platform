<?php

namespace App\Console\Commands;

use App\Models\ConferenceAbstractClaim;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Deletes refused author claims 90 days after the decision (R4-35). Open and confirmed claims are never deleted by age. Reports only the number. */
#[Signature('ern:delete-old-claims')]
#[Description('Delete refused author claims 90 days after the decision')]
class DeleteOldClaims extends Command
{
    public function handle(): int
    {
        $deleted = ConferenceAbstractClaim::query()
            ->where('status', ConferenceAbstractClaim::REFUSED)
            ->where('decided_at', '<=', now()->subDays(ConferenceAbstractClaim::KEEP_REFUSED_DAYS))
            ->delete();

        $this->info("Deleted {$deleted} old author claim(s).");

        return self::SUCCESS;
    }
}
