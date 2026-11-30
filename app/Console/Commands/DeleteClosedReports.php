<?php

namespace App\Console\Commands;

use App\Models\PublicationReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Deletes problem reports 30 days after they were marked done (R2-14). Reports only the number. */
#[Signature('ern:delete-closed-reports')]
#[Description('Delete problem reports 30 days after they were marked done')]
class DeleteClosedReports extends Command
{
    public function handle(): int
    {
        $deleted = PublicationReport::where('status', PublicationReport::DONE)
            ->where('closed_at', '<=', now()->subDays(PublicationReport::KEEP_CLOSED_DAYS))
            ->delete();

        $this->info("Deleted {$deleted} closed problem report(s).");

        return self::SUCCESS;
    }
}
